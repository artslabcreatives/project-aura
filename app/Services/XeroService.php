<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientHistory;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Supplier;
use App\Models\XeroToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class XeroService
{
    private const AUTH_BASE   = 'https://login.xero.com/identity/connect';
    private const TOKEN_URL   = 'https://identity.xero.com/connect/token';
    private const API_BASE    = 'https://api.xero.com/api.xro/2.0';
    private const CONNECT_URL = 'https://api.xero.com/connections';

    // Xero Quote status → local estimate status mapping
    private const STATUS_MAP = [
        'DRAFT'    => 'draft',
        'SENT'     => 'sent',
        'DECLINED' => 'rejected',
        'ACCEPTED' => 'approved',
        'INVOICED' => 'approved',
        'DELETED'  => 'rejected',
    ];

    private function clientId(): string
    {
        return config('services.xero.client_id', '');
    }

    private function clientSecret(): string
    {
        return config('services.xero.client_secret', '');
    }

    private function redirectUri(): string
    {
        return config('services.xero.redirect_uri', '');
    }

    private function scopes(): string
    {
        return trim((string) config('services.xero.scopes', 'accounting.invoices.read offline_access'));
    }

    /**
     * Generate the OAuth2 authorisation URL that redirects the user to Xero's login.
     */
    public function getAuthUrl(string $state): string
    {
        $params = http_build_query([
            'response_type' => 'code',
            'client_id'     => $this->clientId(),
            'redirect_uri'  => $this->redirectUri(),
            'scope'         => $this->scopes(),
            'state'         => $state,
        ]);

        return self::AUTH_BASE . '/authorize?' . $params;
    }

    /**
     * Exchange the authorisation code for access + refresh tokens,
     * fetch the connected tenant and persist everything.
     *
     * @throws \RuntimeException
     */
    public function handleCallback(string $code): XeroToken
    {
        $response = Http::asForm()->withBasicAuth($this->clientId(), $this->clientSecret())
            ->post(self::TOKEN_URL, [
                'grant_type'   => 'authorization_code',
                'code'         => $code,
                'redirect_uri' => $this->redirectUri(),
            ]);

        if ($response->failed()) {
            Log::error('Xero token exchange failed', ['body' => $response->body()]);
            throw new \RuntimeException('Xero token exchange failed: ' . $response->body());
        }

        $tokens = $response->json();

        // Fetch the tenant (organisation) this token belongs to
        $connections = Http::withToken($tokens['access_token'])
            ->get(self::CONNECT_URL)
            ->json();

        $tenant = $connections[0] ?? null;

        return XeroToken::updateOrCreate(
            ['tenant_id' => $tenant['tenantId'] ?? 'unknown'],
            [
                'tenant_name'      => $tenant['tenantName'] ?? null,
                'access_token'     => $tokens['access_token'],
                'refresh_token'    => $tokens['refresh_token'],
                'token_expires_at' => now()->addSeconds($tokens['expires_in']),
            ]
        );
    }

    /**
     * Refresh the stored access token using the refresh token.
     *
     * @throws \RuntimeException
     */
    public function refreshToken(XeroToken $token): XeroToken
    {
        $response = Http::asForm()->withBasicAuth($this->clientId(), $this->clientSecret())
            ->post(self::TOKEN_URL, [
                'grant_type'    => 'refresh_token',
                'refresh_token' => $token->refresh_token,
            ]);

        if ($response->failed()) {
            Log::error('Xero token refresh failed', ['body' => $response->body()]);
            throw new \RuntimeException('Xero token refresh failed. Please reconnect Xero.');
        }

        $tokens = $response->json();

        $token->update([
            'access_token'     => $tokens['access_token'],
            'refresh_token'    => $tokens['refresh_token'] ?? $token->refresh_token,
            'token_expires_at' => now()->addSeconds($tokens['expires_in']),
        ]);

        return $token->fresh();
    }

    /**
     * Return a valid (refreshed if necessary) access token string.
     *
     * @throws \RuntimeException if no token stored or refresh fails
     */
    public function getBearerToken(): string
    {
        $token = XeroToken::current();

        if (!$token) {
            throw new \RuntimeException('Xero is not connected. Please complete the OAuth2 flow first.');
        }

        if ($token->isExpired()) {
            $token = $this->refreshToken($token);
        }

        return $token->access_token;
    }

    /**
     * Fetch all paginated contacts from Xero matching an optional WHERE filter.
     *
     * @throws \RuntimeException
     */
    private function fetchAllXeroContacts(string $bearer, string $tenantId, string $where = ''): array
    {
        $all  = [];
        $page = 1;

        do {
            $params = ['includeArchived' => 'false', 'page' => $page];
            if ($where !== '') {
                $params['where'] = $where;
            }

            $response = Http::withToken($bearer)
                ->withHeaders(['Xero-tenant-id' => $tenantId])
                ->get(self::API_BASE . '/Contacts', $params);

            if ($response->failed()) {
                Log::error('Xero Contacts fetch failed', ['body' => $response->body()]);
                throw new \RuntimeException('Failed to fetch Contacts from Xero: ' . $response->body());
            }

            $batch = $response->json('Contacts') ?? [];
            $all   = array_merge($all, $batch);
            $page++;
        } while (count($batch) === 100);

        return $all;
    }

    /**
     * Fetch every Quote from Xero. The Quotes endpoint returns at most 100 per page,
     * so keep requesting pages until a short page comes back.
     *
     * @throws \RuntimeException
     */
    private function fetchAllXeroQuotes(string $bearer, string $tenantId): array
    {
        $all  = [];
        $page = 1;

        do {
            $response = Http::withToken($bearer)
                ->withHeaders(['Xero-tenant-id' => $tenantId])
                ->get(self::API_BASE . '/Quotes', ['page' => $page]);

            if ($response->failed()) {
                Log::error('Xero Quotes fetch failed', ['page' => $page, 'body' => $response->body()]);
                throw new \RuntimeException('Failed to fetch Quotes from Xero: ' . $response->body());
            }

            $batch = $response->json('Quotes') ?? [];
            $all   = array_merge($all, $batch);
            $page++;
        } while (count($batch) === 100);

        return $all;
    }

    /**
     * Sync only Xero Customers → local clients table.
     * Also removes any previously-imported non-customer contacts from the clients table.
     *
     * Returns ['created', 'merged', 'already_linked', 'skipped', 'removed'].
     */
    public function syncClients(?int $actorId = null): array
    {
        $bearer = $this->getBearerToken();
        $token  = XeroToken::current();

        $contacts = $this->fetchAllXeroContacts($bearer, $token->tenant_id, 'IsCustomer=true');

        // Remove any previously-imported Xero contacts that are not customers
        $customerXeroIds = array_column($contacts, 'ContactID');
        $removed = $this->purgeNonCustomerImports($customerXeroIds);

        $created       = 0;
        $merged        = 0;
        $alreadyLinked = 0;
        $skipped       = 0;

        foreach ($contacts as $contact) {
            try {
                $result = $this->upsertClient($contact, $actorId);
                match ($result) {
                    'created'        => $created++,
                    'merged'         => $merged++,
                    'already_linked' => $alreadyLinked++,
                    default          => $skipped++,
                };
            } catch (\Throwable $e) {
                Log::warning('Failed to sync Xero Contact', [
                    'contact_id' => $contact['ContactID'] ?? null,
                    'error'      => $e->getMessage(),
                ]);
                $skipped++;
            }
        }

        return ['created' => $created, 'merged' => $merged, 'already_linked' => $alreadyLinked, 'skipped' => $skipped, 'removed' => $removed];
    }

    /**
     * Delete local clients that were auto-created by Xero sync but are not in the given customer ID list.
     * Safe: only deletes records with a 'xero_client_created' history entry (not manually-merged ones).
     */
    private function purgeNonCustomerImports(array $customerXeroIds): int
    {
        $xeroCreatedClientIds = ClientHistory::where('action', 'xero_client_created')
            ->pluck('client_id');

        $toDelete = Client::whereNotNull('xero_contact_id')
            ->whereNotIn('xero_contact_id', $customerXeroIds)
            ->whereIn('id', $xeroCreatedClientIds)
            ->whereDoesntHave('estimates')
            ->whereDoesntHave('projects')
            ->whereDoesntHave('invoices')
            ->get();

        foreach ($toDelete as $client) {
            $client->delete();
        }

        return $toDelete->count();
    }

    /**
     * Sync only Xero Suppliers → local suppliers table.
     *
     * Returns ['created', 'already_linked', 'skipped'].
     */
    public function syncSuppliers(?int $actorId = null): array
    {
        $bearer = $this->getBearerToken();
        $token  = XeroToken::current();

        $contacts      = $this->fetchAllXeroContacts($bearer, $token->tenant_id, 'IsSupplier=true');
        $created       = 0;
        $alreadyLinked = 0;
        $skipped       = 0;

        foreach ($contacts as $contact) {
            try {
                $result = $this->upsertSupplier($contact);
                match ($result) {
                    'created'        => $created++,
                    'already_linked' => $alreadyLinked++,
                    default          => $skipped++,
                };
            } catch (\Throwable $e) {
                Log::warning('Failed to sync Xero Supplier', [
                    'contact_id' => $contact['ContactID'] ?? null,
                    'error'      => $e->getMessage(),
                ]);
                $skipped++;
            }
        }

        return ['created' => $created, 'already_linked' => $alreadyLinked, 'skipped' => $skipped];
    }

    /**
     * Upsert a single Xero contact into the local suppliers table.
     *
     * @return string 'created' | 'already_linked' | 'skipped'
     */
    private function upsertSupplier(array $contact): string
    {
        $xeroContactId = $contact['ContactID'] ?? null;
        $name          = trim($contact['Name'] ?? '');

        if (!$xeroContactId || !$name) {
            return 'skipped';
        }

        $existing = Supplier::where('xero_contact_id', $xeroContactId)->first();
        if ($existing) {
            return 'already_linked';
        }

        Supplier::create([
            'company_name'    => $name,
            'email'           => $this->nullableString($contact['EmailAddress'] ?? null),
            'phone'           => $this->extractXeroPhone($contact['Phones'] ?? []),
            'xero_contact_id' => $xeroContactId,
        ]);

        return 'created';
    }

    /**
     * Upsert a single Xero Contact into the local clients table.
     *
     * @return string 'created' | 'merged' | 'already_linked' | 'skipped'
     */
    private function upsertClient(array $contact, ?int $actorId): string
    {
        $xeroContactId = $contact['ContactID'] ?? null;
        $name          = trim($contact['Name'] ?? '');

        if (!$xeroContactId || !$name) {
            return 'skipped';
        }

        // 1. Already linked by xero_contact_id → enrich missing fields
        $existing = Client::where('xero_contact_id', $xeroContactId)->first();
        if ($existing) {
            $this->enrichClientFromXeroContact($existing, $contact);
            return 'already_linked';
        }

        // 2. Name match (case-insensitive) → auto-merge
        $nameMatch = Client::whereRaw('LOWER(company_name) = ?', [strtolower($name)])->first();
        if ($nameMatch) {
            $nameMatch->update(['xero_contact_id' => $xeroContactId]);
            $this->enrichClientFromXeroContact($nameMatch, $contact);

            ClientHistory::create([
                'user_id'     => $actorId,
                'client_id'   => $nameMatch->id,
                'action'      => 'xero_auto_merged',
                'target_name' => $nameMatch->company_name,
                'details'     => [
                    'xero_contact_id'   => $xeroContactId,
                    'xero_contact_name' => $name,
                ],
            ]);

            return 'merged';
        }

        // 3. No match → create new client
        $client = Client::create([
            'company_name'    => $name,
            'tax_number'      => Client::normalizeTaxNumber($this->nullableString($contact['TaxNumber'] ?? null)),
            'email'           => $this->nullableString($contact['EmailAddress'] ?? null),
            'phone'           => $this->extractXeroPhone($contact['Phones'] ?? []),
            'address'         => $this->extractXeroAddress($contact['Addresses'] ?? []),
            'xero_contact_id' => $xeroContactId,
        ]);

        ClientHistory::create([
            'user_id'     => $actorId,
            'client_id'   => $client->id,
            'action'      => 'xero_client_created',
            'target_name' => $client->company_name,
            'details'     => ['xero_contact_id' => $xeroContactId],
        ]);

        return 'created';
    }

    /**
     * Fetch all Quotes from Xero and upsert them as local Estimates.
     * Ensures every estimate has a client by resolving or creating one from the Xero Contact.
     *
     * Returns a summary array ['created' => int, 'updated' => int, 'skipped' => int].
     */
    public function syncEstimates(?int $actorId = null): array
    {
        $bearer = $this->getBearerToken();
        $token  = XeroToken::current();

        $quotes  = $this->fetchAllXeroQuotes($bearer, $token->tenant_id);
        $created = 0;
        $updated = 0;
        $skipped = 0;

        $contactIds = [];
        foreach ($quotes as $quote) {
            try {
                if (!empty($quote['Contact']['ContactID'])) {
                    $contactIds[] = $quote['Contact']['ContactID'];
                }
                $result = $this->upsertEstimate($quote, $actorId);
                match ($result) {
                    'created' => $created++,
                    'updated' => $updated++,
                    default   => $skipped++,
                };
            } catch (\Throwable $e) {
                Log::warning('Failed to sync Xero Quote', [
                    'quote_id' => $quote['QuoteID'] ?? null,
                    'error'    => $e->getMessage(),
                ]);
                $skipped++;
            }
        }

        // Xero /Quotes only returns minimal Contact data (ContactID & Name).
        // Batch-fetch full Contacts from Xero so VAT (TaxNumber), Address, and Phone are synced.
        if (!empty($contactIds)) {
            $this->enrichClientsByXeroContactIds(array_values(array_unique($contactIds)));
        }

        return compact('created', 'updated', 'skipped');
    }

    /**
     * Fetch all Invoices from Xero and sync them with local Projects.
     *
     * Returns a summary array ['synced' => int, 'skipped' => int].
     */
    public function syncInvoices(): array
    {
        $bearer = $this->getBearerToken();
        $token  = XeroToken::current();

        $response = Http::withToken($bearer)
            ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
            ->get(self::API_BASE . '/Invoices', ['Status' => 'AUTHORISED']);

        if ($response->failed()) {
            Log::error('Xero Invoices fetch failed', ['body' => $response->body()]);
            throw new \RuntimeException('Failed to fetch Invoices from Xero: ' . $response->body());
        }

        $invoices = $response->json('Invoices') ?? [];
        $synced = 0;
        $skipped = 0;

        foreach ($invoices as $invoice) {
            try {
                $result = $this->syncInvoiceToProject($invoice);
                if ($result) {
                    $synced++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to sync Xero Invoice', [
                    'invoice_id' => $invoice['InvoiceID'] ?? null,
                    'error'      => $e->getMessage(),
                ]);
                $skipped++;
            }
        }

        return compact('synced', 'skipped');
    }

    /**
     * Sync a single Xero Invoice to a local Project.
     *
     * @return bool true if synced, false if skipped
     */
    private function syncInvoiceToProject(array $invoice): bool
    {
        $invoiceNumber = $invoice['InvoiceNumber'] ?? null;
        $xeroInvoiceId = $invoice['InvoiceID'] ?? null;
        
        if (!$invoiceNumber || !$xeroInvoiceId) {
            return false;
        }

        // Try to find existing Invoice by xero_invoice_id
        $existingInvoice = \App\Models\Invoice::where('xero_invoice_id', $xeroInvoiceId)->first();

        // Try to find a matching project by invoice number or reference
        $project = null;
        if ($existingInvoice && $existingInvoice->project_id) {
            $project = $existingInvoice->project;
        } else {
            $project = \App\Models\Project::where('invoice_number', $invoiceNumber)->first();

            // If not found by invoice number, try to match by client and estimate reference
            if (!$project && isset($invoice['Reference'])) {
                $clientId = $this->resolveClientId($invoice['Contact'] ?? []);
                if ($clientId) {
                    $project = \App\Models\Project::where('client_id', $clientId)
                        ->whereHas('estimate', function ($query) use ($invoice) {
                            $query->where('estimate_number', $invoice['Reference']);
                        })
                        ->first();
                }
            }
        }

        // Resolve client
        $clientId = null;
        if ($project) {
            $clientId = $project->client_id;
        } elseif (isset($invoice['Contact'])) {
            $clientId = $this->resolveClientId($invoice['Contact']);
            if (!$clientId) {
                $clientId = $this->resolveOrCreateClient($invoice['Contact'], null);
            }
        }

        // Update or create Invoice record
        $invoiceData = [
            'source'          => 'xero',
            'project_id'      => $project?->id,
            'client_id'       => $clientId,
            'invoice_number'  => $invoiceNumber,
            'status'          => strtolower($invoice['Status'] ?? 'draft'),
            'amount'          => (float) ($invoice['Total'] ?? 0),
            'currency'        => $invoice['CurrencyCode'] ?? 'USD',
            'issued_at'       => $this->parseXeroDate($invoice['DateString'] ?? null),
            'due_date'        => $this->parseXeroDate($invoice['DueDateString'] ?? null),
            'xero_status'     => $invoice['Status'] ?? null,
            'description'     => $invoice['Reference'] ?? null,
        ];

        if ($existingInvoice) {
            $existingInvoice->update($invoiceData);
        } else {
            $invoiceData['xero_invoice_id'] = $xeroInvoiceId;
            \App\Models\Invoice::create($invoiceData);
        }

        return true;
    }

    /**
     * Upsert a single Xero Quote into the local estimates table.
     * The client is resolved or created from the Xero Contact so every estimate has a client.
     *
     * @return string 'created' | 'updated' | 'skipped'
     */
    private function upsertEstimate(array $quote, ?int $actorId): string
    {
        $xeroId = $quote['QuoteID'] ?? null;
        if (!$xeroId) {
            return 'skipped';
        }

        $status    = self::STATUS_MAP[$quote['Status'] ?? ''] ?? 'draft';
        $clientId  = $this->resolveOrCreateClient($quote['Contact'] ?? [], $actorId);
        $taxRate   = 0.0;
        $subtotal  = (float) ($quote['SubTotal'] ?? 0);
        $taxAmount = (float) ($quote['TotalTax'] ?? 0);
        $total     = (float) ($quote['Total'] ?? 0);

        if ($subtotal > 0 && $taxAmount > 0) {
            $taxRate = round($taxAmount / $subtotal * 100, 2);
        }

        $existing = Estimate::where('xero_estimate_id', $xeroId)->first();

        $data = [
            'xero_estimate_id'    => $xeroId,
            'estimate_number'     => $quote['QuoteNumber'] ?? null,
            'reference'           => $this->nullableString($quote['Reference'] ?? null),
            'title'               => $this->resolveQuoteTitle($quote),
            'description'         => $this->nullableString($quote['Summary'] ?? null),
            'client_id'           => $clientId,
            'status'              => $status,
            'notes'               => $this->nullableString($quote['Terms'] ?? null),
            'issue_date'          => $this->parseXeroDate($quote['DateString'] ?? null),
            'valid_until'         => $this->parseXeroDate($quote['ExpiryDateString'] ?? null),
            'currency'            => $quote['CurrencyCode'] ?? 'USD',
            'tax_rate'            => $taxRate,
            'subtotal'            => $subtotal,
            'tax_amount'          => $taxAmount,
            'total'               => $total,
            'xero_last_synced_at' => now(),
        ];

        return DB::transaction(function () use ($existing, $data, $quote) {
            if ($existing) {
                $existing->update($data);
                $this->syncLineItems($existing, $quote['LineItems'] ?? []);
                return 'updated';
            }

            $estimate = Estimate::create($data);
            $this->syncLineItems($estimate, $quote['LineItems'] ?? []);
            return 'created';
        });
    }

    private function resolveQuoteTitle(array $quote): string
    {
        $title = $this->nullableString($quote['Title'] ?? null);

        if ($title !== null) {
            return $title;
        }

        $quoteNumber = $this->nullableString($quote['QuoteNumber'] ?? null);

        if ($quoteNumber !== null) {
            return $quoteNumber;
        }

        return 'Xero Quote';
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Replace line items for an estimate with data from Xero.
     */
    private function syncLineItems(Estimate $estimate, array $lineItems): void
    {
        $estimate->items()->delete();

        foreach ($lineItems as $idx => $item) {
            $qty   = (float) ($item['Quantity'] ?? 1);
            $price = (float) ($item['UnitAmount'] ?? 0);
            $lineAmt = (float) ($item['LineAmount'] ?? ($qty * $price));

            $estimate->items()->create([
                'description' => $item['Description'] ?? '',
                'quantity'    => $qty,
                'unit_price'  => $price,
                'total'       => round($lineAmt, 2),
                'sort_order'  => $idx,
            ]);
        }
    }

    /**
     * Resolve a Xero Contact to a local Client ID, or create one if none exists.
     * Used during estimate sync to ensure every estimate has a client.
     *
     * - Checks by xero_contact_id first.
     * - Falls back to case-insensitive name match (auto-merge).
     * - Creates a new client if neither matches.
     *
     * Returns null only when the contact name is empty.
     */
    private function resolveOrCreateClient(array $contact, ?int $actorId): ?int
    {
        $xeroContactId = $this->nullableString($contact['ContactID'] ?? null);
        $name          = trim($contact['Name'] ?? '');

        if (!$name) {
            return null;
        }

        // 1. Already linked by xero_contact_id
        if ($xeroContactId) {
            $linked = Client::where('xero_contact_id', $xeroContactId)->first();
            if ($linked) {
                $this->enrichClientFromXeroContact($linked, $contact);
                return $linked->id;
            }
        }

        // 2. Name match (case-insensitive) → auto-merge
        $nameMatch = Client::whereRaw('LOWER(company_name) = ?', [strtolower($name)])->first();
        if ($nameMatch) {
            if ($xeroContactId && !$nameMatch->xero_contact_id) {
                $nameMatch->update(['xero_contact_id' => $xeroContactId]);

                ClientHistory::create([
                    'user_id'     => $actorId,
                    'client_id'   => $nameMatch->id,
                    'action'      => 'xero_auto_merged',
                    'target_name' => $nameMatch->company_name,
                    'details'     => [
                        'xero_contact_id'   => $xeroContactId,
                        'xero_contact_name' => $name,
                    ],
                ]);
            }
            $this->enrichClientFromXeroContact($nameMatch, $contact);
            return $nameMatch->id;
        }

        // 3. No match → create new client
        $client = Client::create([
            'company_name'    => $name,
            'tax_number'      => Client::normalizeTaxNumber($this->nullableString($contact['TaxNumber'] ?? null)),
            'email'           => $this->nullableString($contact['EmailAddress'] ?? null),
            'phone'           => $this->extractXeroPhone($contact['Phones'] ?? []),
            'address'         => $this->extractXeroAddress($contact['Addresses'] ?? []),
            'xero_contact_id' => $xeroContactId,
        ]);

        ClientHistory::create([
            'user_id'     => $actorId,
            'client_id'   => $client->id,
            'action'      => 'xero_client_created',
            'target_name' => $client->company_name,
            'details'     => ['xero_contact_id' => $xeroContactId],
        ]);

        return $client->id;
    }

    /**
     * Fetch a single Contact from Xero by ContactID and update the local Client record.
     */
    public function syncClientFromXero(Client $client): Client
    {
        if (!$client->xero_contact_id || !$this->isConnected()) {
            return $client;
        }

        try {
            $bearer = $this->getBearerToken();
            $token  = XeroToken::current();

            $response = Http::withToken($bearer)
                ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
                ->get(self::API_BASE . '/Contacts/' . $client->xero_contact_id);

            if ($response->successful()) {
                $contact = $response->json('Contacts.0');
                if ($contact) {
                    $this->enrichClientFromXeroContact($client, $contact);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to sync single client from Xero: ' . $e->getMessage());
        }

        return $client->fresh();
    }

    /**
     * Batch-fetch Contacts from Xero by ContactIDs, enrich local Client records,
     * and return a map keyed by Xero ContactID.
     *
     * @return array<string, array>
     */
    public function enrichClientsByXeroContactIds(array $contactIds): array
    {
        $contactsById = [];
        $contactIds = array_values(array_unique(array_filter($contactIds)));
        if (empty($contactIds) || !$this->isConnected()) {
            return $contactsById;
        }

        try {
            $bearer = $this->getBearerToken();
            $token  = XeroToken::current();

            foreach (array_chunk($contactIds, 40) as $chunk) {
                $response = Http::withToken($bearer)
                    ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
                    ->get(self::API_BASE . '/Contacts', [
                        'IDs' => implode(',', $chunk),
                    ]);

                if ($response->successful()) {
                    foreach ($response->json('Contacts') ?? [] as $contact) {
                        $xeroContactId = $contact['ContactID'] ?? null;
                        if (!$xeroContactId) {
                            continue;
                        }
                        $contactsById[$xeroContactId] = $contact;
                        $client = Client::where('xero_contact_id', $xeroContactId)->first();
                        if ($client) {
                            $this->enrichClientFromXeroContact($client, $contact);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to batch enrich clients from Xero: ' . $e->getMessage());
        }

        return $contactsById;
    }

    /**
     * Update a local Client's fields (tax_number, address, phone, email) from a Xero Contact payload.
     */
    public function enrichClientFromXeroContact(Client $client, array $contact): void
    {
        $updates = [];

        $taxNumber = Client::normalizeTaxNumber($this->nullableString($contact['TaxNumber'] ?? null));
        $address   = $this->extractXeroAddress($contact['Addresses'] ?? []);
        $phone     = $this->extractXeroPhone($contact['Phones'] ?? []);
        $email     = $this->nullableString($contact['EmailAddress'] ?? null);

        if ($taxNumber !== null && $taxNumber !== $client->getRawOriginal('tax_number')) {
            $updates['tax_number'] = $taxNumber;
        }
        if ($address !== null && $address !== $client->address) {
            $updates['address'] = $address;
        }
        if ($phone !== null && $phone !== $client->phone) {
            $updates['phone'] = $phone;
        }
        if ($email !== null && $email !== $client->email) {
            $updates['email'] = $email;
        }

        if (!empty($updates)) {
            $client->update($updates);
        }
    }

    /**
     * Extract formatted address from Xero Contact Addresses array.
     */
    public function extractXeroAddress(array $addresses): ?string
    {
        if (empty($addresses)) {
            return null;
        }

        $ordered = array_merge(
            array_filter($addresses, fn($a) => ($a['AddressType'] ?? '') === 'STREET'),
            array_filter($addresses, fn($a) => ($a['AddressType'] ?? '') === 'POBOX'),
            $addresses
        );

        foreach ($ordered as $addr) {
            $rawParts = [
                $addr['AddressLine1'] ?? '',
                $addr['AddressLine2'] ?? '',
                $addr['AddressLine3'] ?? '',
                $addr['AddressLine4'] ?? '',
                $addr['City'] ?? '',
                $addr['Region'] ?? '',
                $addr['PostalCode'] ?? '',
                $addr['Country'] ?? '',
            ];

            $cleanParts = [];
            foreach ($rawParts as $part) {
                $lines = preg_split('/[\r\n]+/', (string) $part);
                foreach ($lines as $line) {
                    $line = trim($line, " \t\n\r\0\x0B,");
                    if ($line !== '') {
                        $cleanParts[] = $line;
                    }
                }
            }

            if (!empty($cleanParts)) {
                return implode(', ', $cleanParts);
            }
        }

        return null;
    }

    /**
     * Extract formatted phone number from Xero Contact Phones array.
     */
    public function extractXeroPhone(array $phones): ?string
    {
        if (empty($phones)) {
            return null;
        }

        $ordered = array_merge(
            array_filter($phones, fn($p) => ($p['PhoneType'] ?? '') === 'DEFAULT'),
            array_filter($phones, fn($p) => ($p['PhoneType'] ?? '') === 'MOBILE'),
            array_filter($phones, fn($p) => ($p['PhoneType'] ?? '') === 'DDI'),
            $phones
        );

        foreach ($ordered as $phone) {
            $num = trim((string) ($phone['PhoneNumber'] ?? ''));
            if ($num === '') {
                continue;
            }

            $country = trim((string) ($phone['PhoneCountryCode'] ?? ''));
            $area    = trim((string) ($phone['PhoneAreaCode'] ?? ''));

            if (preg_match('/^[a-zA-Z\s:.\-]+$/', $area)) {
                $area = '';
            }

            $parts = array_filter([$country, $area, $num], fn($v) => $v !== '');
            return implode(' ', $parts);
        }

        return null;
    }

    /**
     * Attempt to match a Xero Contact to a local Client by xero_contact_id or company name.
     * Returns null when no match is found.
     * Used for invoice syncing where we need lookup only (not create).
     */
    private function resolveClientId(array $contact): ?int
    {
        $xeroContactId = $this->nullableString($contact['ContactID'] ?? null);
        $name          = trim($contact['Name'] ?? '');

        if ($xeroContactId) {
            $linked = Client::where('xero_contact_id', $xeroContactId)->first();
            if ($linked) {
                return $linked->id;
            }
        }

        if (!$name) {
            return null;
        }

        $client = Client::whereRaw('LOWER(company_name) = ?', [strtolower($name)])->first();
        return $client?->id;
    }

    /**
     * Parse Xero date strings like "2026-03-17T00:00:00" into "Y-m-d".
     */
    private function parseXeroDate(?string $dateString): ?string
    {
        if (!$dateString) {
            return null;
        }
        try {
            return \Carbon\Carbon::parse($dateString)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Check whether Xero has been connected (tokens stored).
     */
    public function isConnected(): bool
    {
        return XeroToken::current() !== null;
    }

    /**
     * Return metadata about the current Xero connection.
     */
    public function getConnectionStatus(): array
    {
        $token = XeroToken::current();
        if (!$token) {
            return ['connected' => false];
        }

        return [
            'connected'        => true,
            'tenant_name'      => $token->tenant_name,
            'tenant_id'        => $token->tenant_id,
            'token_expires_at' => $token->token_expires_at,
            'token_is_expired' => $token->isExpired(),
        ];
    }

    /**
     * Fetch available Xero Purchase Orders and Quotes from Xero that are not yet linked to any local project.
     * Optionally filtered by Xero Contact ID.
     */
    public function getAvailablePurchaseOrders(?string $xeroContactId = null): array
    {
        $bearer = $this->getBearerToken();
        $token  = XeroToken::current();

        $allCandidates = [];

        // 1. Fetch Purchase Orders (Authorised and Billed)
        $poWhere = '(Status=="AUTHORISED" OR Status=="BILLED")';
        if ($xeroContactId) {
            $poWhere .= " AND Contact.ContactID == GUID(\"$xeroContactId\")";
        }

        $poResponse = Http::withToken($bearer)
            ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
            ->get(self::API_BASE . '/PurchaseOrders', ['where' => $poWhere]);

        if ($poResponse->successful()) {
            $pos = $poResponse->json('PurchaseOrders') ?? [];
            foreach ($pos as $po) {
                $allCandidates[] = [
                    'PurchaseOrderID'     => $po['PurchaseOrderID'],
                    'PurchaseOrderNumber' => $po['PurchaseOrderNumber'],
                    'DateString'          => $po['DateString'] ?? $po['Date'] ?? null,
                    'Status'              => $po['Status'],
                    'Total'               => $po['Total'],
                    'CurrencyCode'        => $po['CurrencyCode'],
                    'Contact'             => $po['Contact'],
                    'Reference'           => $po['Reference'] ?? '',
                    'Type'                => 'Purchase Order',
                ];
            }
        } else {
            Log::error('Xero PurchaseOrders fetch failed in getAvailablePurchaseOrders', [
                'status' => $poResponse->status(),
                'body' => $poResponse->body(),
                'where' => $poWhere
            ]);
        }

        // 2. Fetch Quotes (Sent, Accepted and Invoiced) - Often used as POs by users
        $quoteWhere = '(Status=="SENT" OR Status=="ACCEPTED" OR Status=="INVOICED")';
        if ($xeroContactId) {
            $quoteWhere .= " AND Contact.ContactID == GUID(\"$xeroContactId\")";
        }

        $quoteResponse = Http::withToken($bearer)
            ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
            ->get(self::API_BASE . '/Quotes', ['where' => $quoteWhere]);

        if ($quoteResponse->successful()) {
            $quotes = $quoteResponse->json('Quotes') ?? [];
            foreach ($quotes as $quote) {
                $allCandidates[] = [
                    'PurchaseOrderID'     => $quote['QuoteID'], // Map to ID
                    'PurchaseOrderNumber' => $quote['QuoteNumber'], // Map to Number
                    'DateString'          => $quote['DateString'] ?? $quote['Date'] ?? null,
                    'Status'              => $quote['Status'],
                    'Total'               => $quote['Total'],
                    'CurrencyCode'        => $quote['CurrencyCode'],
                    'Contact'             => $quote['Contact'],
                    'Reference'           => $quote['Reference'] ?? '',
                    'Type'                => 'Quote',
                ];
            }
        } else {
            Log::error('Xero Quotes fetch failed in getAvailablePurchaseOrders', [
                'status' => $quoteResponse->status(),
                'body' => $quoteResponse->body(),
                'where' => $quoteWhere
            ]);
        }

        // Filter out candidates already linked to projects by their number
        $usedNumbers = \App\Models\Project::whereNotNull('po_number')
            ->pluck('po_number')
            ->toArray();

        $available = array_filter($allCandidates, function ($candidate) use ($usedNumbers) {
            return !in_array($candidate['PurchaseOrderNumber'], $usedNumbers);
        });

        return array_values($available);
    }

    /**
     * Fetch a single Xero Invoice by ID with full Contact and LineItems.
     *
     * @throws \RuntimeException
     */
    public function getInvoiceDetail(string $xeroInvoiceId): array
    {
        $bearer = $this->getBearerToken();
        $token  = XeroToken::current();

        $response = Http::withToken($bearer)
            ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
            ->get(self::API_BASE . '/Invoices/' . $xeroInvoiceId);

        if ($response->failed()) {
            Log::error('Xero Invoice detail fetch failed', ['body' => $response->body()]);
            throw new \RuntimeException('Failed to fetch Invoice from Xero: ' . $response->body());
        }

        $invoices = $response->json('Invoices') ?? [];
        if (empty($invoices)) {
            throw new \RuntimeException('Invoice not found in Xero.');
        }

        return $invoices[0];
    }

    /**
     * Batch-fetch Xero Invoices with full LineItems and enriched Contacts,
     * returning a map keyed by Xero InvoiceID.
     *
     * @param  string[]  $xeroInvoiceIds
     * @return array<string, array>
     */
    public function getInvoicesBatch(array $xeroInvoiceIds): array
    {
        $invoicesById = [];
        $ids = array_values(array_unique(array_filter($xeroInvoiceIds)));
        if (empty($ids) || !$this->isConnected()) {
            return $invoicesById;
        }

        try {
            $bearer = $this->getBearerToken();
            $token  = XeroToken::current();

            foreach (array_chunk($ids, 40) as $chunk) {
                $response = Http::withToken($bearer)
                    ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
                    ->get(self::API_BASE . '/Invoices', [
                        'IDs' => implode(',', $chunk),
                    ]);

                if ($response->successful()) {
                    foreach ($response->json('Invoices') ?? [] as $inv) {
                        $xeroId = $inv['InvoiceID'] ?? null;
                        if ($xeroId) {
                            $invoicesById[$xeroId] = $inv;
                        }
                    }
                } else {
                    Log::warning('Xero batch invoices fetch failed', ['body' => $response->body()]);
                }
            }

            // Batch endpoint omits TaxNumber/Addresses/Phones on Contact; hydrate from /Contacts
            $contactIds = [];
            foreach ($invoicesById as $inv) {
                if (!empty($inv['Contact']['ContactID'])) {
                    $contactIds[] = $inv['Contact']['ContactID'];
                }
            }
            $contactsById = $this->enrichClientsByXeroContactIds($contactIds);
            foreach ($invoicesById as $id => $inv) {
                $cid = $inv['Contact']['ContactID'] ?? null;
                if ($cid && isset($contactsById[$cid])) {
                    $invoicesById[$id]['Contact'] = $contactsById[$cid];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to batch fetch Xero invoices: ' . $e->getMessage());
        }

        return $invoicesById;
    }

    /**
     * Fetch all authorised invoices from Xero for use in dropdowns.
     * Returns a simplified array with ID, Number, Contact Name, and Total.
     */
    public function listInvoicesForDropdown(): array
    {
        $bearer = $this->getBearerToken();
        $token  = XeroToken::current();

        $response = Http::withToken($bearer)
            ->withHeaders(['Xero-tenant-id' => $token->tenant_id])
            ->get(self::API_BASE . '/Invoices', [
                'where'   => 'Type=="ACCREC"',
                'order'   => 'Date DESC',
            ]);

        if ($response->failed()) {
            Log::error('Xero Invoices list fetch failed', ['body' => $response->body()]);
            return [];
        }

        $invoices = $response->json('Invoices') ?? [];

        return collect($invoices)->map(fn ($inv) => [
            'id'     => $inv['InvoiceID'],
            'number' => $inv['InvoiceNumber'] ?? 'N/A',
            'contact' => $inv['Contact']['Name'] ?? 'Unknown',
            'total'  => number_format((float) ($inv['Total'] ?? 0), 2),
            'status' => $inv['Status'] ?? '',
            'date'   => $inv['DateString'] ?? '',
        ])->toArray();
    }
}
