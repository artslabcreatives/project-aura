<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\InvoiceTemplate;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

class InvoicePdfService
{
    /**
     * Decompress PDF version 1.5+ using node/pdf-lib or qpdf if available.
     */
    public static function decompressPdfIfNeeded(string $filePath): string
    {
        if (!function_exists('exec')) {
            return $filePath;
        }

        $handle = @fopen($filePath, 'r');
        if (!$handle) {
            return $filePath;
        }
        $header = fread($handle, 1024);
        fclose($handle);

        // If PDF version is 1.4 or lower, FPDI can read it directly
        if (preg_match('/%PDF-1\.[0-4]/', $header)) {
            return $filePath;
        }

        $decryptedPath = sys_get_temp_dir() . '/' . md5($filePath) . '.decrypted.pdf';

        // 1. Try node.js conversion with pdf-lib (highly reliable and project-packaged)
        $nodeScript = base_path('scratch/convert_pdf_cli.cjs');
        if (file_exists($nodeScript)) {
            $cmd = "node " . escapeshellarg($nodeScript) . " " . escapeshellarg($filePath) . " " . escapeshellarg($decryptedPath) . " 2>&1";
            $output = [];
            $returnCode = -1;
            @\exec($cmd, $output, $returnCode);
            if ($returnCode === 0 && file_exists($decryptedPath)) {
                return $decryptedPath;
            }
        }

        // 2. Fallback to system qpdf if available
        $hasQpdf = trim(@\shell_exec('which qpdf 2>/dev/null') ?? '');
        if (!empty($hasQpdf)) {
            $cmd = "qpdf --qdf --object-streams=disable " . escapeshellarg($filePath) . " " . escapeshellarg($decryptedPath) . " 2>&1";
            $output = [];
            $returnCode = -1;
            @\exec($cmd, $output, $returnCode);
            if ($returnCode === 0 && file_exists($decryptedPath)) {
                return $decryptedPath;
            }
        }

        \Illuminate\Support\Facades\Log::warning("Could not decompress PDF template. FPDI may fail.");
        return $filePath;
    }

    /**
     * Generate a filled PDF from a template and data array.
     *
     * @param  InvoiceTemplate  $template   The template with mappings
     * @param  array            $data       Key-value pairs matching variable names
     * @return string           Raw PDF content
     */
    public function generate(InvoiceTemplate $template, array $data): string
    {
        // Clean all string values in $data to prevent UTF-8 characters from breaking FPDF
        $cleanFn = function ($val) use (&$cleanFn) {
            if (is_array($val)) {
                return array_map($cleanFn, $val);
            }
            return is_string($val) ? $this->cleanPdfString($val) : $val;
        };
        $data = array_map($cleanFn, $data);

        // Always strip trailing "-7000" from supplier & purchaser TINs before rendering
        if (isset($data['supplier_tin']) && is_string($data['supplier_tin'])) {
            $data['supplier_tin'] = Client::normalizeTaxNumber($data['supplier_tin']) ?? '';
        }
        if (isset($data['purchaser_tin']) && is_string($data['purchaser_tin'])) {
            $data['purchaser_tin'] = Client::normalizeTaxNumber($data['purchaser_tin']) ?? '';
        }

        // Intercept and handle the Gazette Tax Invoice format dynamically to avoid overlaps
        if (str_contains(strtolower($template->name), 'tax vat') || str_contains(strtolower($template->pdf_path), 'tax vat')) {
            return $this->generateDynamicGazettePdf($template, $data);
        }

        $pdf = new class extends Fpdi {
            public function Footer()
            {
                $this->SetY(-15);
                $this->SetX(15);
                $this->SetFont('Helvetica', '', 8);
                $this->SetTextColor(0, 0, 0);
                $this->Cell(0, 10, 'Company Registration No: PV 114441.  Registered Office: 110, Havelock Road, Colombo 05', 0, 0, 'L');
            }
        };

        $originalPath = $template->absolute_pdf_path;
        $workPath = self::decompressPdfIfNeeded($originalPath);

        try {
            // Import the template page
            $pdf->setSourceFile($workPath);
            $templatePage = $pdf->importPage(1);
            $size = $pdf->getTemplateSize($templatePage);

            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($templatePage);
        } finally {
            // Clean up temporary decrypted file if it was created
            if ($workPath !== $originalPath && file_exists($workPath)) {
                @unlink($workPath);
            }
        }

        // Set default font
        $pdf->SetTextColor(0, 0, 0);

        // Iterate over mappings and place text
        foreach ($template->mappings ?? [] as $mapping) {
            $variable = $mapping['variable'] ?? '';
            $value    = $data[$variable] ?? '';

            if ($value === '' || $value === null) {
                continue;
            }

            $x         = (float) ($mapping['x'] ?? 0);
            $y         = (float) ($mapping['y'] ?? 0);
            $width     = (float) ($mapping['width'] ?? 60);
            $fontSize  = (int) ($mapping['font_size'] ?? 9);
            $alignment = $mapping['alignment'] ?? 'L';
            $maxHeight = (float) ($mapping['max_height'] ?? 5);

            $pdf->SetFont('Helvetica', '', $fontSize);
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($width, $maxHeight, $value, 0, $alignment);
        }

        return $pdf->Output('S');
    }

    /**
     * Generate the Sri Lankan Gazette Tax Invoice PDF dynamically to avoid overlaps.
     */
    public function generateDynamicGazettePdf(InvoiceTemplate $template, array $data): string
    {
        $pdf = new class extends Fpdi {
            public function Footer()
            {
                $this->SetY(-15);
                $this->SetX(15);
                $this->SetFont('Helvetica', '', 8);
                $this->SetTextColor(0, 0, 0);
                $this->Cell(0, 10, 'Company Registration No: PV 114441.  Registered Office: 110, Havelock Road, Colombo 05, Western Province, 00500, Sri Lanka.', 0, 0, 'L');
            }
        };
        
        $originalPath = $template->absolute_pdf_path;
        $workPath = self::decompressPdfIfNeeded($originalPath);
        
        try {
            // Import the template page to get the Gazette header with Sinhala text
            $pdf->setSourceFile($workPath);
            $templatePage = $pdf->importPage(1);
            $size = $pdf->getTemplateSize($templatePage);

            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($templatePage);
        } finally {
            if ($workPath !== $originalPath && file_exists($workPath)) {
                @unlink($workPath);
            }
        }

        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetLineWidth(0.2);

        // Draw a solid white rectangle to cover the entire template page (hiding the Gazette header)
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect(0, 0, 210, 297, 'F');

        // Draw Artslab logo at top right
        $logoPath = public_path('logo-artslab.png');
        if (file_exists($logoPath)) {
            $pdf->Image($logoPath, 150, 12, 45);
        }

        // Quotations (estimates) reuse this layout with their own labels
        $isQuotation = ($data['document_type'] ?? '') === 'quotation';
        $docTitle    = $isQuotation ? 'Quotation' : 'Tax Invoice';

        // Center title box (Shifted up by 10mm, font size 14)
        $pdf->SetXY(80, 30);
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->Cell(50, 10, $docTitle, 1, 0, 'C');

        // Row 1: Date of Invoice, Reference & Tax Invoice No (Shifted up by 10mm)
        $pdf->Rect(15, 46, 60, 8);
        $pdf->SetXY(17, 46);
        $pdf->SetFont('Helvetica', 'B', 8);
        // Quotation labels are shorter, so size their cells to the text to keep values close
        $dateLabel  = $isQuotation ? 'Date of Quote:' : 'Date of Invoice:';
        $dateLabelW = $isQuotation ? $pdf->GetStringWidth($dateLabel) + 2 : 22;
        $pdf->Cell($dateLabelW, 8, $dateLabel, 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(56 - $dateLabelW, 8, $data['invoice_date'] ?? '', 0, 0, 'L');

        $pdf->Rect(75, 46, 60, 8);
        $pdf->SetXY(77, 46);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(15, 8, 'Reference:', 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(41, 8, $data['reference'] ?? '', 0, 0, 'L');

        $pdf->Rect(135, 46, 60, 8);
        $pdf->SetXY(137, 46);
        $pdf->SetFont('Helvetica', 'B', 8);
        $numberLabel  = $isQuotation ? 'Quote No.:' : 'Tax Invoice No.:';
        $numberLabelW = $isQuotation ? $pdf->GetStringWidth($numberLabel) + 2 : 24;
        $pdf->Cell($numberLabelW, 8, $numberLabel, 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(56 - $numberLabelW, 8, $data['invoice_number'] ?? '', 0, 0, 'L');

        // Row 2: Supplier & Purchaser details (Dynamic height to remove gap above Telephone No)
        $suppAddr = $data['supplier_address'] ?? '';
        $purchAddr = $data['purchaser_address'] ?? '';

        // Supplier details inside box
        $pdf->SetXY(17, 58);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(24, 4, "Supplier's TIN:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(62, 4, $data['supplier_tin'] ?? '', 0, 1, 'L');

        $pdf->SetX(17);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(24, 4, "Supplier's Name:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(62, 4, $data['supplier_name'] ?? '', 0, 1, 'L');

        $pdf->SetX(17);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(15, 4, "Address:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $suppAddrY = $pdf->GetY();
        $pdf->SetXY(32, $suppAddrY);
        $pdf->MultiCell(71, 4, $suppAddr, 0, 'L');

        $suppPhoneY = $pdf->GetY();
        $pdf->SetXY(17, $suppPhoneY);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(24, 4, "Telephone No:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(62, 4, $data['supplier_phone'] ?? '', 0, 1, 'L');
        $suppFinalY = $pdf->GetY();

        // Purchaser details inside box
        $pdf->SetXY(107, 58);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(26, 4, "Purchaser's TIN:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(60, 4, $data['purchaser_tin'] ?? '', 0, 1, 'L');

        $pdf->SetX(107);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(26, 4, "Purchaser's Name:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(60, 4, $data['purchaser_name'] ?? '', 0, 1, 'L');

        $pdf->SetX(107);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(15, 4, "Address:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $purchAddrY = $pdf->GetY();
        $pdf->SetXY(122, $purchAddrY);
        $pdf->MultiCell(71, 4, $purchAddr, 0, 'L');

        $purchPhoneY = $pdf->GetY();
        $pdf->SetXY(107, $purchPhoneY);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(26, 4, "Telephone No:", 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(60, 4, $data['purchaser_phone'] ?? '', 0, 1, 'L');
        $purchFinalY = $pdf->GetY();

        // Draw Row 2 outer rectangles dynamically based on content height
        $maxY = max($suppFinalY, $purchFinalY);
        $row2Height = max(24, ($maxY - 56) + 2);
        $pdf->Rect(15, 56, 90, $row2Height);
        $pdf->Rect(105, 56, 90, $row2Height);

        // Row 3: Date of Supply & Place of Supply
        $row3Y = 56 + $row2Height + 2;
        $pdf->Rect(15, $row3Y, 90, 8);
        $pdf->SetXY(17, $row3Y);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(28, 8, 'Date of Supply:', 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(60, 8, $data['delivery_date'] ?? '', 0, 0, 'L');

        $pdf->Rect(105, $row3Y, 90, 8);
        $pdf->SetXY(107, $row3Y);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(28, 8, 'Place of Supply:', 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(60, 8, $data['place_of_supply'] ?? '', 0, 0, 'L');

        // Row 4: Additional Information if any (Conditional)
        $row4Y = $row3Y + 8 + 2;
        $infoText = trim($data['additional_info'] ?? '');
        if ($infoText !== '') {
            $fullLabel = 'Additional Information if any: ';
            $fullInfoText = $fullLabel . $infoText;
            $pdf->SetFont('Helvetica', '', 8);
            $infoLines = $this->calculateNbLines($pdf, 178, $fullInfoText);
            $infoHeight = max(($infoLines * 4) + 4, 16);

            $pdf->Rect(15, $row4Y, 180, $infoHeight);

            $pdf->SetLeftMargin(17);
            $pdf->SetRightMargin(17);
            $pdf->SetXY(17, $row4Y + 2);

            $pdf->SetFont('Helvetica', 'B', 8);
            $pdf->Write(4, $fullLabel);
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->Write(4, $infoText);

            $pdf->SetLeftMargin(10);
            $pdf->SetRightMargin(10);

            // Table Start Y
            $tableY = $row4Y + $infoHeight + 2;
        } else {
            // Table Start Y if no Additional Information
            $tableY = $row4Y;
        }
        $pdf->SetXY(15, $tableY);

        // Draw header boxes
        $pdf->Rect(15, $tableY, 20, 12);
        $pdf->Rect(35, $tableY, 90, 12);
        $pdf->Rect(125, $tableY, 20, 12);
        $pdf->Rect(145, $tableY, 20, 12);
        $pdf->Rect(165, $tableY, 30, 12);

        // Header Text
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->SetXY(15, $tableY + 4);
        $pdf->Cell(20, 4, 'Reference', 0, 0, 'C');
        $pdf->SetXY(35, $tableY + 4);
        $pdf->Cell(90, 4, 'Description of Goods or Services', 0, 0, 'C');
        $pdf->SetXY(125, $tableY + 4);
        $pdf->Cell(20, 4, 'Quantity', 0, 0, 'C');
        $pdf->SetXY(145, $tableY + 4);
        $pdf->Cell(20, 4, 'Unit Price', 0, 0, 'C');
        $pdf->SetXY(165, $tableY + 1);
        $pdf->MultiCell(30, 3.3, "Amount\nExcluding VAT\n(Rs.)", 0, 'C');

        // Loop over line items
        $currentY = $tableY + 12;
        $pdf->SetFont('Helvetica', '', 8);

        $lineHeight = 4.5;
        $minRowHeight = 8;
        $pageLimitY = 250; // Page break threshold

        // Build list of items
        $items = [];
        if (!empty($data['items']) && is_array($data['items'])) {
            $items = $data['items'];
        } else {
            // Find all numbered items in $data
            $maxItem = 0;
            foreach ($data as $k => $v) {
                if (preg_match('/^item_(\d+)_(?:ref|description|quantity|unit_price|amount)$/', (string) $k, $matches)) {
                    $maxItem = max($maxItem, (int) $matches[1]);
                }
            }
            $limit = max(5, $maxItem);
            for ($i = 1; $i <= $limit; $i++) {
                $items[] = [
                    'ref'           => $data["item_{$i}_ref"] ?? '',
                    'desc'          => $data["item_{$i}_description"] ?? '',
                    'discount_note' => $data["item_{$i}_discount_note"] ?? '',
                    'qty'           => $data["item_{$i}_quantity"] ?? '',
                    'price'         => $data["item_{$i}_unit_price"] ?? '',
                    'amount'        => $data["item_{$i}_amount"] ?? '',
                ];
            }
        }

        foreach ($items as $idx => $item) {
            $ref          = $item['ref'] ?? (string) ($idx + 1);
            $desc         = $item['desc'] ?? ($item['description'] ?? '');
            $discountNote = trim((string) ($item['discount_note'] ?? ''));
            $qty          = $item['qty'] ?? ($item['quantity'] ?? '');
            $price        = $item['price'] ?? ($item['unit_price'] ?? '');
            $amount       = $item['amount'] ?? '';

            $isEmpty = empty($ref) && empty($desc) && empty($qty) && empty($price) && empty($amount);

            if ($isEmpty) {
                continue; // Skip empty rows completely
            }

            // Calculate lines of description (and optional small red discount note)
            $pdf->SetFont('Helvetica', '', 8);
            $nbLines = $this->calculateNbLines($pdf, 88, $desc);
            $noteLineHeight = 3.5;
            $noteGap = 0.8;
            $noteHeight = 0.0;
            if ($discountNote !== '') {
                $pdf->SetFont('Helvetica', 'I', 6.5);
                $noteLines = $this->calculateNbLines($pdf, 88, $discountNote);
                $noteHeight = $noteGap + ($noteLines * $noteLineHeight);
                $pdf->SetFont('Helvetica', '', 8);
            }
            $rowHeight = max(($nbLines * $lineHeight) + $noteHeight + 4, $minRowHeight);

            // Check page break
            if ($currentY + $rowHeight > $pageLimitY) {
                // Add page break
                $pdf->AddPage('P', 'A4');
                $currentY = 20;

                // Running header on continuation page
                $pdf->SetFont('Helvetica', '', 8);
                $pdf->SetXY(15, 12);
                $pdf->Cell(90, 5, $docTitle . ': ' . ($data['invoice_number'] ?? ''), 0, 0, 'L');
                if (!empty($data['reference'])) {
                    $pdf->Cell(90, 5, 'Ref: ' . $data['reference'], 0, 0, 'R');
                }

                // Redraw table headers on new page
                $pdf->Rect(15, $currentY, 20, 12);
                $pdf->Rect(35, $currentY, 90, 12);
                $pdf->Rect(125, $currentY, 20, 12);
                $pdf->Rect(145, $currentY, 20, 12);
                $pdf->Rect(165, $currentY, 30, 12);

                $pdf->SetFont('Helvetica', 'B', 8);
                $pdf->SetXY(15, $currentY + 4);
                $pdf->Cell(20, 4, 'Reference', 0, 0, 'C');
                $pdf->SetXY(35, $currentY + 4);
                $pdf->Cell(90, 4, 'Description of Goods or Services', 0, 0, 'C');
                $pdf->SetXY(125, $currentY + 4);
                $pdf->Cell(20, 4, 'Quantity', 0, 0, 'C');
                $pdf->SetXY(145, $currentY + 4);
                $pdf->Cell(20, 4, 'Unit Price', 0, 0, 'C');
                $pdf->SetXY(165, $currentY + 1);
                $pdf->MultiCell(30, 3.3, "Amount\nExcluding VAT\n(Rs.)", 0, 'C');

                $currentY += 12;
                $pdf->SetFont('Helvetica', '', 8);
            }

            // Draw row borders
            $pdf->Rect(15, $currentY, 20, $rowHeight);
            $pdf->Rect(35, $currentY, 90, $rowHeight);
            $pdf->Rect(125, $currentY, 20, $rowHeight);
            $pdf->Rect(145, $currentY, 20, $rowHeight);
            $pdf->Rect(165, $currentY, 30, $rowHeight);

            // Draw content
            // Reference (centered)
            $pdf->SetXY(15, $currentY + ($rowHeight - 4) / 2);
            $pdf->Cell(20, 4, (string) $ref, 0, 0, 'C');

            // Description (left-aligned, multi-line)
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetXY(36, $currentY + 2);
            $pdf->MultiCell(88, $lineHeight, (string) $desc, 0, 'L');

            if ($discountNote !== '') {
                $pdf->SetXY(36, $pdf->GetY() + $noteGap);
                $pdf->SetFont('Helvetica', 'I', 6.5);
                $pdf->SetTextColor(200, 0, 0);
                $pdf->MultiCell(88, $noteLineHeight, $discountNote, 0, 'L');
                $pdf->SetTextColor(0, 0, 0);
                $pdf->SetFont('Helvetica', '', 8);
            }

            // Quantity (centered)
            $pdf->SetXY(125, $currentY + ($rowHeight - 4) / 2);
            $pdf->Cell(20, 4, (string) $qty, 0, 0, 'C');

            // Unit Price (right-aligned)
            $pdf->SetXY(145, $currentY + ($rowHeight - 4) / 2);
            $pdf->Cell(18, 4, (string) $price, 0, 0, 'R');

            // Amount (right-aligned)
            $pdf->SetXY(165, $currentY + ($rowHeight - 4) / 2);
            $pdf->Cell(28, 4, (string) $amount, 0, 0, 'R');

            $currentY += $rowHeight;
        }

        // Compute Totals (Subtotal, Discount, Total after discount, SSCL 2.5%, VAT 18%, Grand Total)
        $subtotalStr = $data['subtotal'] ?? '0.00';
        $subtotalVal = (float) str_replace(',', '', $subtotalStr);

        $discountAmtVal = (float) str_replace(',', '', (string) ($data['discount_amount'] ?? '0'));
        $hasOverrideDiscount = !empty($data['has_discount']) || ($discountAmtVal > 0);

        // Line-item discount inclusion or overall discount
        $totalLineDiscountVal = isset($data['total_line_discount'])
            ? (float) str_replace(',', '', (string) $data['total_line_discount'])
            : 0.0;

        if ($totalLineDiscountVal > 0 && $hasOverrideDiscount) {
            $hasDiscount = true;
            $discountVal = $totalLineDiscountVal + $discountAmtVal;
            $grossSubtotalVal = $subtotalVal + $totalLineDiscountVal;
            $totalAfterDiscountVal = isset($data['total_after_discount'])
                ? (float) str_replace(',', '', (string) $data['total_after_discount'])
                : max(0, $subtotalVal - $discountAmtVal);
            $discountLabel = !empty($data['discount_label']) ? $data['discount_label'] : 'Discount';
        } elseif ($totalLineDiscountVal > 0) {
            $hasDiscount = true;
            $discountVal = $totalLineDiscountVal;
            $grossSubtotalVal = $subtotalVal + $totalLineDiscountVal;
            $totalAfterDiscountVal = $subtotalVal;
            $discountLabel = 'Discount';
        } elseif ($hasOverrideDiscount) {
            $hasDiscount = true;
            $discountVal = $discountAmtVal;
            $grossSubtotalVal = $subtotalVal;
            $totalAfterDiscountVal = isset($data['total_after_discount'])
                ? (float) str_replace(',', '', (string) $data['total_after_discount'])
                : max(0, $subtotalVal - $discountAmtVal);
            $discountLabel = !empty($data['discount_label']) ? $data['discount_label'] : 'Discount';
        } else {
            $hasDiscount = false;
            $discountVal = 0.0;
            $grossSubtotalVal = $subtotalVal;
            $totalAfterDiscountVal = $subtotalVal;
            $discountLabel = 'Discount';
        }

        $grossSubtotalStr = number_format($grossSubtotalVal, 2);
        $discountAmtStr = number_format($discountVal, 2);
        $totalAfterDiscountStr = number_format($totalAfterDiscountVal, 2);

        $ssclVal = isset($data['sscl_amount']) && $data['sscl_amount'] !== ''
            ? (float) str_replace(',', '', (string) $data['sscl_amount'])
            : ($totalAfterDiscountVal * 0.025);
        $vatBaseVal = $totalAfterDiscountVal + $ssclVal;
        $vatVal = isset($data['vat_amount']) && $data['vat_amount'] !== ''
            ? (float) str_replace(',', '', (string) $data['vat_amount'])
            : ($vatBaseVal * 0.18);
        $totalVal = $totalAfterDiscountVal + $ssclVal + $vatVal;

        $ssclAmountText = number_format($ssclVal, 2);
        $vatRateText = '18%';
        $vatAmountText = number_format($vatVal, 2);
        $totalWithVatText = number_format($totalVal, 2);

        $amountPaidVal = isset($data['amount_paid']) && $data['amount_paid'] !== ''
            ? (float) str_replace(',', '', (string) $data['amount_paid'])
            : 0.0;
        $hasPartialPayment = !$isQuotation && $amountPaidVal > 0.001;
        $amountDueVal = $hasPartialPayment ? max(0.0, $totalVal - $amountPaidVal) : $totalVal;

        $amountPaidText = number_format($amountPaidVal, 2);
        $amountDueText = number_format($amountDueVal, 2);
        $totalInWordsText = $this->numberToWords($hasPartialPayment ? $amountDueVal : $totalVal);

        $vatBaseText = number_format($vatBaseVal, 2);

        // Check if totals block (including word amount & payment mode) fits on current page
        if ($isQuotation) {
            $totalsRowCount = $hasDiscount ? 7 : 5;
        } else {
            $totalsRowCount = ($hasDiscount ? 6 : 4) + ($hasPartialPayment ? 2 : 0);
        }
        $fullTotalsHeight = ($totalsRowCount * 8) + 4 + 8 + 8;

        if ($currentY + $fullTotalsHeight > 265) {
            $pdf->AddPage('P', 'A4');
            $currentY = 20;

            // Running header on continuation page
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->SetXY(15, 12);
            $pdf->Cell(90, 5, $docTitle . ': ' . ($data['invoice_number'] ?? ''), 0, 0, 'L');
            if (!empty($data['reference'])) {
                $pdf->Cell(90, 5, 'Ref: ' . $data['reference'], 0, 0, 'R');
            }
        }

        // Totals Rows
        $pdf->SetFont('Helvetica', 'B', 8);

        $drawTotalsRow = function (string $label, string $value) use ($pdf, &$currentY) {
            $rowH = 8;

            $pdf->Rect(15, $currentY, 150, $rowH);
            $pdf->SetXY(17, $currentY);
            $pdf->Cell(148, 8, $label, 0, 0, 'L');

            $pdf->Rect(165, $currentY, 30, $rowH);
            $pdf->SetXY(165, $currentY);
            $pdf->Cell(28, 8, $value, 0, 0, 'R');

            $currentY += $rowH;
        };

        if ($isQuotation) {
            // Quotation layout: Subtotal -> Discount -> Subtotal after Discount -> SSCL -> Subtotal with SSCL -> VAT -> TOTAL
            if ($hasDiscount) {
                $drawTotalsRow('Subtotal', $grossSubtotalStr);
                $drawTotalsRow($discountLabel, $discountAmtStr);
                $drawTotalsRow('Subtotal after Discount', $totalAfterDiscountStr);
            } else {
                $drawTotalsRow('Subtotal', $grossSubtotalStr);
            }
            $drawTotalsRow('SSCL 2.5%', $ssclAmountText);
            $drawTotalsRow('Subtotal with SSCL 2.5%', $vatBaseText);
            $drawTotalsRow("VAT {$vatRateText}", $vatAmountText);
            $drawTotalsRow('TOTAL', $totalWithVatText);
        } else {
            // Tax invoice layout: Sub Total -> Discount -> Total -> SSCL -> VAT -> Total Amount including TAX
            if ($hasDiscount) {
                $drawTotalsRow('Sub Total', $grossSubtotalStr);
                $drawTotalsRow($discountLabel, $discountAmtStr);
                $drawTotalsRow('Total', $totalAfterDiscountStr);
            } else {
                $drawTotalsRow('Total Value of Supply', $grossSubtotalStr);
            }
            $drawTotalsRow('SSCL 2.5%', $ssclAmountText);
            $drawTotalsRow("VAT {$vatRateText}", $vatAmountText);
            $drawTotalsRow('Total Amount including TAX', $totalWithVatText);
            if ($hasPartialPayment) {
                $drawTotalsRow('Less amount paid', $amountPaidText);
                $drawTotalsRow('Amount due', $amountDueText);
            }
        }

        // Bottom Boxes: Word Amount & Payment Mode
        $currentY += 4; // 4mm space

        // Total Amount / Amount Due in words
        $pdf->Rect(15, $currentY, 180, 8);
        $pdf->SetXY(17, $currentY);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(32, 8, $hasPartialPayment ? 'Amount Due in words:' : 'Total Amount in words:', 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(144, 8, $totalInWordsText, 0, 0, 'L');

        $currentY += 8;

        // Mode of Payment
        $pdf->Rect(15, $currentY, 180, 8);
        $pdf->SetXY(17, $currentY);
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->Cell(28, 8, 'Mode of Payment:', 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(148, 8, $data['payment_mode'] ?? '', 0, 0, 'L');

        $currentY += 8;

        // Calculate due date (delivery date + 15 working days)
        $dueDateText = '';
        $deliveryDateStr = $data['delivery_date'] ?? '';
        $deliveryDate = null;
        if (!empty($deliveryDateStr)) {
            try {
                // Try to parse 'm/d/Y' format first
                $deliveryDate = \Carbon\Carbon::createFromFormat('m/d/Y', $deliveryDateStr);
            } catch (\Exception $e) {
                try {
                    $deliveryDate = \Carbon\Carbon::parse($deliveryDateStr);
                } catch (\Exception $ex) {
                    $deliveryDate = null;
                }
            }
        }

        if (!$deliveryDate && !empty($data['invoice_date'])) {
            try {
                $deliveryDate = \Carbon\Carbon::createFromFormat('m/d/Y', $data['invoice_date']);
            } catch (\Exception $e) {
                try {
                    $deliveryDate = \Carbon\Carbon::parse($data['invoice_date']);
                } catch (\Exception $ex) {
                    $deliveryDate = null;
                }
            }
        }

        if (!$deliveryDate) {
            $deliveryDate = \Carbon\Carbon::now();
        }

        // Add weekdays (working/business days), unless a custom due date was chosen
        $dueDays = isset($data['due_days']) ? (int) $data['due_days'] : 15;
        $customDueDate = null;
        if (!empty($data['due_date'])) {
            try {
                $customDueDate = \Carbon\Carbon::parse($data['due_date']);
            } catch (\Exception $e) {
                $customDueDate = null;
            }
        }
        $dueDate = $customDueDate ?? $deliveryDate->copy()->addWeekdays($dueDays);
        $dueDateText = $dueDate->format('d M Y');
        $settlementText = $customDueDate
            ? "Payments need to be settled on or before {$dueDateText}."
            : "Payments need to be settled within {$dueDays} business days from the invoice date.";

        $blockHeight = 55;
        if ($currentY + 10 + $blockHeight > 270) {
            $pdf->AddPage('P', 'A4');
            $currentY = 20;

            // Running header on continuation page
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->SetXY(15, 12);
            $pdf->Cell(90, 5, $docTitle . ': ' . ($data['invoice_number'] ?? ''), 0, 0, 'L');
            if (!empty($data['reference'])) {
                $pdf->Cell(90, 5, 'Ref: ' . $data['reference'], 0, 0, 'R');
            }
        } else {
            $currentY += 10;
        }

        // Paragraph 1: Due Date & settlement terms
        $pdf->SetXY(15, $currentY);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(180, 5, 'Due Date: ' . $dueDateText, 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->SetFont('Helvetica', '', 8.5);
        $pdf->Cell(180, 4, $settlementText, 0, 1, 'L');

        $currentY = $pdf->GetY() + 4;

        // Paragraph 2: Bank Details
        $pdf->SetXY(15, $currentY);
        $pdf->SetFont('Helvetica', '', 8.5);
        $pdf->Cell(180, 4, 'White Star Web Solutions (Pvt) Ltd', 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->Cell(180, 4, '103414008857', 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->Cell(180, 4, 'Sampath Bank', 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->Cell(180, 4, 'Thimbirigasyaya Branch', 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->Cell(180, 4, 'SWIFT Code : BSAMLKLX', 0, 1, 'L');

        $currentY = $pdf->GetY() + 4;

        // Paragraph 3: Cheques
        $pdf->SetXY(15, $currentY);
        $pdf->Cell(180, 4, 'All cheques to be drawn in favour of White Star Web Solutions (Pvt) Ltd.', 0, 1, 'L');

        $currentY = $pdf->GetY() + 4;

        // Paragraph 4: Invoice ref in description
        $pdf->SetXY(15, $currentY);
        $pdf->Cell(180, 4, "Please use your invoice number in the transaction description so we can see when you've paid.", 0, 1, 'L');

        $currentY = $pdf->GetY() + 4;

        // Paragraph 5: Computer generated warning
        $pdf->SetXY(15, $currentY);
        $pdf->Cell(180, 4, 'This document is computer generated. No signature is required.', 0, 1, 'L');

        return $pdf->Output('S');
    }

    /**
     * Compute number of wrapped lines for a given text.
     */
    private function calculateNbLines($pdf, float $w, string $txt): int
    {
        $txt = str_replace("\r\n", "\n", $txt);
        $txt = str_replace("\r", "\n", $txt);
        $cMargin = isset($pdf->cMargin) ? $pdf->cMargin : 1.0;
        $wmax = $w - 2 * $cMargin; // Subtract cell margins on both sides
        $lines = 0;
        $paragraphs = explode("\n", $txt);
        foreach ($paragraphs as $para) {
            if ($para === '') {
                $lines++;
                continue;
            }
            $words = explode(' ', $para);
            $currentLine = '';
            foreach ($words as $word) {
                $testLine = $currentLine === '' ? $word : $currentLine . ' ' . $word;
                if ($pdf->GetStringWidth($testLine) > $wmax) {
                    $lines++;
                    $currentLine = $word;
                } else {
                    $currentLine = $testLine;
                }
            }
            if ($currentLine !== '') {
                $lines++;
            }
        }
        return max($lines, 1);
    }

    /**
     * Build the data array from Xero invoice details + system settings.
     *
     * @param  array  $xeroInvoice    Full Xero invoice (with Contact + LineItems)
     * @param  array  $overrides      Manual overrides (delivery_date, place_of_supply, etc.)
     * @return array  Key-value pairs for all available template variables
     */
    public function buildDataFromXeroInvoice(array $xeroInvoice, array $overrides = []): array
    {
        $contact   = $xeroInvoice['Contact'] ?? [];
        $lineItems = $xeroInvoice['LineItems'] ?? [];

        $subtotal  = (float) ($xeroInvoice['SubTotal'] ?? 0);
        $taxAmount = (float) ($xeroInvoice['TotalTax'] ?? 0);
        $total     = (float) ($xeroInvoice['Total'] ?? 0);
        $vatRate   = $subtotal > 0 ? round($taxAmount / $subtotal * 100, 0) : 18;

        $localClient = null;
        if (!empty($contact['ContactID'])) {
            $localClient = \App\Models\Client::where('xero_contact_id', $contact['ContactID'])->first();
        }
        if (!$localClient && !empty($contact['Name'])) {
            $localClient = \App\Models\Client::whereRaw('LOWER(company_name) = ?', [strtolower(trim($contact['Name']))])->first();
        }
        if ($localClient && !empty($contact)) {
            app(\App\Services\XeroService::class)->enrichClientFromXeroContact($localClient, $contact);
            $localClient->refresh();
        }

        $xeroTin   = Client::normalizeTaxNumber((string) ($contact['TaxNumber'] ?? '')) ?? '';
        $xeroAddr  = $this->formatXeroAddress($contact['Addresses'] ?? []);
        $xeroPhone = $this->formatXeroPhone($contact['Phones'] ?? []);

        $data = [
            'invoice_date'   => $this->formatXeroDate($xeroInvoice['DateString'] ?? $xeroInvoice['Date'] ?? null),
            'reference'      => (array_key_exists('reference', $overrides) && $overrides['reference'] !== null)
                ? $overrides['reference']
                : ($xeroInvoice['Reference'] ?? ''),
            'invoice_number' => $this->formatInvoiceSerialNumber(
                $xeroInvoice['InvoiceNumber'] ?? '',
                $xeroInvoice['DateString'] ?? $xeroInvoice['Date'] ?? null
            ),

            // Supplier (from system settings)
            'supplier_tin'     => Client::normalizeTaxNumber(SystemSetting::get('company_tin', '103262879')) ?? '103262879',
            'supplier_name'    => SystemSetting::get('company_name', 'WHITE STAR WEB SOLUTIONS PVT LTD'),
            'supplier_address' => SystemSetting::get('company_address', '110, Havelock Road, Colombo 05'),
            'supplier_phone'   => SystemSetting::get('company_phone', '0776273901'),

            // Purchaser (from overrides -> Xero Contact -> local Client)
            'purchaser_tin'     => Client::normalizeTaxNumber(!empty($overrides['purchaser_tin']) ? $overrides['purchaser_tin'] : ($xeroTin !== '' ? $xeroTin : ($localClient?->tax_number ?? ''))) ?? '',
            'purchaser_name'    => !empty($overrides['purchaser_name']) ? $overrides['purchaser_name'] : (($contact['Name'] ?? '') ?: ($localClient?->company_name ?? '')),
            'purchaser_address' => !empty($overrides['purchaser_address']) ? $overrides['purchaser_address'] : ($xeroAddr !== '' ? $xeroAddr : ($localClient?->address ?? '')),
            'purchaser_phone'   => !empty($overrides['purchaser_phone']) ? $overrides['purchaser_phone'] : ($xeroPhone !== '' ? $xeroPhone : ($localClient?->phone ?? '')),

            // Details
            'delivery_date'   => !empty($overrides['delivery_date']) ? $overrides['delivery_date'] : $this->formatXeroDate($xeroInvoice['DateString'] ?? null),
            'place_of_supply' => $overrides['place_of_supply'] ?? '110, Havelock Road, Colombo 05',
            'additional_info' => $overrides['additional_info'] ?? '',

            // Totals
            'subtotal'       => number_format($subtotal, 2),
            'sscl_amount'    => number_format($subtotal * 0.025, 2),
            'vat_rate'       => $vatRate . '%',
            'vat_amount'     => number_format($taxAmount, 2),
            'total_with_vat' => number_format($total, 2),
            'total_in_words' => $this->numberToWords($total),

            // Footer
            'payment_mode' => $overrides['payment_mode'] ?? '',
            'due_days'     => $overrides['due_days'] ?? 15,
            'due_date'     => $overrides['due_date'] ?? null,
        ];

        // Apply discount overrides if present
        $discountType = $overrides['discount_type'] ?? 'none';
        $discountValue = (float) ($overrides['discount_value'] ?? 0);
        $totals = $this->calculateTotals($subtotal, $discountType, $discountValue);
        $data = array_merge($data, $totals);

        // Include partial payment recorded in Xero (only when some payment/credit exists and invoice is still unpaid)
        $xeroStatus     = strtoupper((string) ($xeroInvoice['Status'] ?? ''));
        $amountPaid     = (float) ($xeroInvoice['AmountPaid'] ?? 0);
        $amountCredited = (float) ($xeroInvoice['AmountCredited'] ?? 0);
        $xeroAmountDue  = isset($xeroInvoice['AmountDue']) ? (float) $xeroInvoice['AmountDue'] : null;
        $totalPaid      = $amountPaid + $amountCredited;

        if ($totalPaid > 0.001 && $xeroStatus !== 'PAID' && ($xeroAmountDue === null || $xeroAmountDue > 0.001)) {
            $data['amount_paid'] = number_format($totalPaid, 2);
        }

        // Line items
        $itemsData = [];
        $totalLineDiscount = 0.0;
        foreach ($lineItems as $i => $item) {
            $n = $i + 1;
            $qty = (float) ($item['Quantity'] ?? 0);
            $price = (float) ($item['UnitAmount'] ?? 0);
            $lineAmt = (float) ($item['LineAmount'] ?? ($qty * $price));

            $desc = $item['Description'] ?? '';
            $discountNote = '';
            $origTotal = $qty * $price;
            if ($origTotal > 0 && $lineAmt < $origTotal) {
                $totalLineDiscount += max(0, $origTotal - $lineAmt);
                $explicitRate = isset($item['DiscountRate']) && is_numeric($item['DiscountRate'])
                    ? (float) $item['DiscountRate']
                    : null;
                $discountNote = $this->formatItemDiscountNote($origTotal, $lineAmt, $explicitRate);
            }

            $qtyFormatted = ((float) $qty == (int) $qty) ? number_format($qty, 0) : rtrim(rtrim(number_format($qty, 2), '0'), '.');
            $priceFormatted = number_format($price, 2);
            $amountFormatted = number_format($origTotal, 2);

            $data["item_{$n}_ref"]           = (string) $n;
            $data["item_{$n}_description"]   = $desc;
            $data["item_{$n}_discount_note"] = $discountNote;
            $data["item_{$n}_quantity"]      = $qtyFormatted;
            $data["item_{$n}_unit_price"]    = $priceFormatted;
            $data["item_{$n}_amount"]        = $amountFormatted;

            $itemsData[] = [
                'ref'           => (string) $n,
                'desc'          => $desc,
                'discount_note' => $discountNote,
                'qty'           => $qtyFormatted,
                'price'         => $priceFormatted,
                'amount'        => $amountFormatted,
            ];
        }

        $data['total_line_discount'] = number_format($totalLineDiscount, 2);

        // Backwards compatibility for static templates: ensure keys item_1 through item_5 exist
        for ($k = count($lineItems) + 1; $k <= 5; $k++) {
            $data["item_{$k}_ref"]         = '';
            $data["item_{$k}_description"] = '';
            $data["item_{$k}_quantity"]    = '';
            $data["item_{$k}_unit_price"]  = '';
            $data["item_{$k}_amount"]      = '';
        }

        $data['items'] = $itemsData;

        return $data;
    }

    /**
     * Build data array from a local Invoice model (for invoices not from Xero).
     */
    public function buildDataFromLocalInvoice(\App\Models\Invoice $invoice, array $overrides = []): array
    {
        $client = $invoice->client;
        if ($client && $client->xero_contact_id && empty($overrides['_skip_client_xero_sync'])) {
            $client = app(\App\Services\XeroService::class)->syncClientFromXero($client);
        }
        $amount = (float) ($invoice->amount ?? 0);

        $data = [
            'invoice_date'   => $invoice->issued_at?->format('m/d/Y') ?? now()->format('m/d/Y'),
            'reference'      => (array_key_exists('reference', $overrides) && $overrides['reference'] !== null)
                ? $overrides['reference']
                : ($invoice->description ?? ''),
            'invoice_number' => $this->formatInvoiceSerialNumber(
                $invoice->invoice_number ?? '',
                $invoice->issued_at?->toDateString()
            ),

            'supplier_tin'     => Client::normalizeTaxNumber(SystemSetting::get('company_tin', '103262879')) ?? '103262879',
            'supplier_name'    => SystemSetting::get('company_name', 'WHITE STAR WEB SOLUTIONS PVT LTD'),
            'supplier_address' => SystemSetting::get('company_address', '110, Havelock Road, Colombo 05'),
            'supplier_phone'   => SystemSetting::get('company_phone', '0776273901'),

            'purchaser_tin'     => Client::normalizeTaxNumber(!empty($overrides['purchaser_tin']) ? $overrides['purchaser_tin'] : ($client?->tax_number ?? '')) ?? '',
            'purchaser_name'    => !empty($overrides['purchaser_name']) ? $overrides['purchaser_name'] : ($client?->company_name ?? ''),
            'purchaser_address' => !empty($overrides['purchaser_address']) ? $overrides['purchaser_address'] : ($client?->address ?? ''),
            'purchaser_phone'   => !empty($overrides['purchaser_phone']) ? $overrides['purchaser_phone'] : ($client?->phone ?? ''),

            'delivery_date'   => !empty($overrides['delivery_date']) ? $overrides['delivery_date'] : ($invoice->issued_at?->format('m/d/Y') ?? now()->format('m/d/Y')),
            'place_of_supply' => $overrides['place_of_supply'] ?? '110, Havelock Road, Colombo 05',
            'additional_info' => $overrides['additional_info'] ?? ($invoice->description ?? ''),

            'subtotal'       => number_format($amount, 2),
            'sscl_amount'    => number_format($amount * 0.025, 2),
            'vat_rate'       => ($overrides['vat_rate'] ?? '18') . '%',
            'vat_amount'     => $overrides['vat_amount'] ?? '',
            'total_with_vat' => $overrides['total_with_vat'] ?? number_format($amount, 2),
            'total_in_words' => $this->numberToWords($amount),

            'payment_mode' => $overrides['payment_mode'] ?? '',
            'due_days'     => $overrides['due_days'] ?? 15,
            'due_date'     => $overrides['due_date'] ?? null,
        ];

        // Apply discount overrides if present
        $discountType = $overrides['discount_type'] ?? 'none';
        $discountValue = (float) ($overrides['discount_value'] ?? 0);
        $totals = $this->calculateTotals($amount, $discountType, $discountValue);
        $data = array_merge($data, $totals);

        $desc = $invoice->description ?: ($invoice->invoice_number ?: 'Invoice Item');
        $itemRow = [
            'ref'    => '1',
            'desc'   => $desc,
            'qty'    => '1',
            'price'  => number_format($amount, 2),
            'amount' => number_format($amount, 2),
        ];
        $data['items'] = [$itemRow];

        for ($i = 0; $i < 5; $i++) {
            $n = $i + 1;
            if ($i === 0) {
                $data["item_{$n}_ref"]         = '1';
                $data["item_{$n}_description"] = $desc;
                $data["item_{$n}_quantity"]    = '1';
                $data["item_{$n}_unit_price"]  = number_format($amount, 2);
                $data["item_{$n}_amount"]      = number_format($amount, 2);
            } else {
                $data["item_{$n}_ref"]         = '';
                $data["item_{$n}_description"] = '';
                $data["item_{$n}_quantity"]    = '';
                $data["item_{$n}_unit_price"]  = '';
                $data["item_{$n}_amount"]      = '';
            }
        }

        return $data;
    }

    /**
     * Build data array from a local Estimate model.
     */
    public function buildDataFromLocalEstimate(\App\Models\Estimate $estimate, array $overrides = []): array
    {
        $client = $estimate->client;
        if ($client && $client->xero_contact_id && empty($overrides['_skip_client_xero_sync'])) {
            $client = app(\App\Services\XeroService::class)->syncClientFromXero($client);
        }
        $items = $estimate->items()->get();

        $subtotal  = (float) ($estimate->subtotal ?? 0);
        $taxAmount = (float) ($estimate->tax_amount ?? 0);
        $total     = (float) ($estimate->total ?? 0);
        $vatRate   = $estimate->tax_rate ?? 0;

        $data = [
            // Marks this as a quotation so the PDF renders the quotation totals layout
            'document_type'  => 'quotation',

            // Header
            'invoice_date'   => $estimate->issue_date?->format('m/d/Y') ?? now()->format('m/d/Y'),
            'reference'      => (array_key_exists('reference', $overrides) && $overrides['reference'] !== null)
                ? $overrides['reference']
                : ($estimate->reference ?? $estimate->estimate_number ?? ''),
            'invoice_number' => $this->formatInvoiceSerialNumber(
                $estimate->estimate_number ?? '',
                $estimate->issue_date?->toDateString()
            ),

            // Supplier (from system settings)
            'supplier_tin'     => Client::normalizeTaxNumber(SystemSetting::get('company_tin', '103262879')) ?? '103262879',
            'supplier_name'    => SystemSetting::get('company_name', 'WHITE STAR WEB SOLUTIONS PVT LTD'),
            'supplier_address' => SystemSetting::get('company_address', '110, Havelock Road, Colombo 05'),
            'supplier_phone'   => SystemSetting::get('company_phone', '0776273901'),

            // Purchaser (from Client model)
            'purchaser_tin'     => Client::normalizeTaxNumber(!empty($overrides['purchaser_tin']) ? $overrides['purchaser_tin'] : ($client?->tax_number ?? '')) ?? '',
            'purchaser_name'    => !empty($overrides['purchaser_name']) ? $overrides['purchaser_name'] : ($client?->company_name ?? ''),
            'purchaser_address' => !empty($overrides['purchaser_address']) ? $overrides['purchaser_address'] : ($client?->address ?? ''),
            'purchaser_phone'   => !empty($overrides['purchaser_phone']) ? $overrides['purchaser_phone'] : ($client?->phone ?? ''),

            // Details
            'delivery_date'   => !empty($overrides['delivery_date']) ? $overrides['delivery_date'] : ($estimate->issue_date?->format('m/d/Y') ?? now()->format('m/d/Y')),
            'place_of_supply' => $overrides['place_of_supply'] ?? '110, Havelock Road, Colombo 05',
            'additional_info' => $overrides['additional_info'] ?? '',

            // Totals
            'subtotal'       => number_format($subtotal, 2),
            'sscl_amount'    => number_format($subtotal * 0.025, 2),
            'vat_rate'       => $vatRate . '%',
            'vat_amount'     => number_format($taxAmount, 2),
            'total_with_vat' => number_format($total, 2),
            'total_in_words' => $this->numberToWords($total),

            // Footer
            'payment_mode' => $overrides['payment_mode'] ?? '',
            'due_days'     => $overrides['due_days'] ?? 15,
            'due_date'     => $overrides['due_date'] ?? null,
        ];

        // Apply discount overrides if present
        if ($subtotal <= 0 && $items->count() > 0) {
            $subtotal = (float) $items->sum(fn($it) => (float)($it->total ?? ($it->quantity * $it->unit_price)));
        }
        $discountType = $overrides['discount_type'] ?? 'none';
        $discountValue = (float) ($overrides['discount_value'] ?? 0);
        $totals = $this->calculateTotals($subtotal, $discountType, $discountValue);
        $data = array_merge($data, $totals);

        // Line items
        $itemsData = [];
        $totalLineDiscount = 0.0;
        foreach ($items as $i => $item) {
            $n = $i + 1;
            $qty = (float) ($item->quantity ?? 0);
            $price = (float) ($item->unit_price ?? 0);
            $lineAmt = (float) ($item->total ?? ($qty * $price));

            $desc = $item->description ?? '';
            $discountNote = '';
            $origTotal = $qty * $price;
            if ($origTotal > 0 && $lineAmt < $origTotal) {
                $totalLineDiscount += max(0, $origTotal - $lineAmt);
                $discountNote = $this->formatItemDiscountNote($origTotal, $lineAmt);
            }

            $qtyFormatted = ((float) $qty == (int) $qty) ? number_format($qty, 0) : rtrim(rtrim(number_format($qty, 2), '0'), '.');
            $priceFormatted = number_format($price, 2);
            $amountFormatted = number_format($origTotal, 2);

            $data["item_{$n}_ref"]           = (string) $n;
            $data["item_{$n}_description"]   = $desc;
            $data["item_{$n}_discount_note"] = $discountNote;
            $data["item_{$n}_quantity"]      = $qtyFormatted;
            $data["item_{$n}_unit_price"]    = $priceFormatted;
            $data["item_{$n}_amount"]        = $amountFormatted;

            $itemsData[] = [
                'ref'           => (string) $n,
                'desc'          => $desc,
                'discount_note' => $discountNote,
                'qty'           => $qtyFormatted,
                'price'         => $priceFormatted,
                'amount'        => $amountFormatted,
            ];
        }

        $data['total_line_discount'] = number_format($totalLineDiscount, 2);

        // Backwards compatibility for static templates: ensure keys item_1 through item_5 exist
        for ($k = count($items) + 1; $k <= 5; $k++) {
            $data["item_{$k}_ref"]         = '';
            $data["item_{$k}_description"] = '';
            $data["item_{$k}_quantity"]    = '';
            $data["item_{$k}_unit_price"]  = '';
            $data["item_{$k}_amount"]      = '';
        }

        $data['items'] = $itemsData;

        return $data;
    }

    /**
     * Format a per-item discount note to display in small red text beneath the item description.
     */
    private function formatItemDiscountNote(float $origTotal, float $lineAmt, ?float $explicitRate = null): string
    {
        $discountAmt = $origTotal - $lineAmt;
        if ($origTotal <= 0 || $discountAmt < 0.01) {
            return '';
        }

        if ($explicitRate !== null && $explicitRate > 0 && abs($origTotal * ($explicitRate / 100) - $discountAmt) < 0.05) {
            $pctStr = rtrim(rtrim(number_format($explicitRate, 2), '0'), '.');
            return "(*{$pctStr}% discount applied to this item)";
        }

        $rawPct = ($discountAmt / $origTotal) * 100;
        $roundedPct = (int) round($rawPct);
        $pct2 = round($rawPct, 2);

        if ($roundedPct > 0 && abs($origTotal * ($roundedPct / 100) - $discountAmt) < 0.05) {
            return "(*{$roundedPct}% discount applied to this item)";
        }

        if ($pct2 > 0 && abs($origTotal * ($pct2 / 100) - $discountAmt) < 0.05) {
            $pctStr = rtrim(rtrim(number_format($pct2, 2), '0'), '.');
            return "(*{$pctStr}% discount applied to this item)";
        }

        $amtStr = number_format($discountAmt, 2);
        if ($roundedPct > 0) {
            return "(*{$roundedPct}% discount applied to this item - Rs. {$amtStr})";
        }

        return "(*Rs. {$amtStr} discount applied to this item)";
    }

    /**
     * Calculate invoice totals with optional discount, SSCL (2.5%), and VAT (18%).
     */
    public function calculateTotals(float $rawSubtotal, ?string $discountType = 'none', float $discountValue = 0): array
    {
        $discountAmount = 0.0;
        $discountLabel = '';

        if (!empty($discountType) && $discountType !== 'none' && $discountValue > 0) {
            if ($discountType === 'percentage' || $discountType === 'percent') {
                $discountAmount = $rawSubtotal * ($discountValue / 100);
                $discountLabel = 'Discount (' . rtrim(rtrim(number_format($discountValue, 2), '0'), '.') . '%)';
            } elseif ($discountType === 'fixed') {
                $discountAmount = min($rawSubtotal, $discountValue);
                $discountLabel = 'Discount';
            }
        }

        $totalAfterDiscount = max(0, $rawSubtotal - $discountAmount);
        $ssclAmount = $totalAfterDiscount * 0.025;
        $vatBase = $totalAfterDiscount + $ssclAmount;
        $vatAmount = $vatBase * 0.18;
        $totalWithVat = $totalAfterDiscount + $ssclAmount + $vatAmount;

        return [
            'subtotal'             => number_format($rawSubtotal, 2),
            'discount_type'        => $discountType ?? 'none',
            'discount_value'       => $discountValue,
            'discount_amount'      => number_format($discountAmount, 2),
            'discount_label'       => $discountLabel,
            'has_discount'         => $discountAmount > 0,
            'total_after_discount' => number_format($totalAfterDiscount, 2),
            'sscl_amount'          => number_format($ssclAmount, 2),
            'vat_rate'             => '18%',
            'vat_amount'           => number_format($vatAmount, 2),
            'total_with_vat'       => number_format($totalWithVat, 2),
            'total_in_words'       => $this->numberToWords($totalWithVat),
        ];
    }

    /**
     * Format a Xero date string into Y-m-d.
     */
    private function formatXeroDate(?string $dateString): string
    {
        if (!$dateString) {
            return '';
        }
        try {
            return \Carbon\Carbon::parse($dateString)->format('m/d/Y');
        } catch (\Throwable) {
            return $dateString;
        }
    }

    /**
     * Format the Invoice Serial Number to YYMMM_QQQQ_XXXXX format.
     */
    public function formatInvoiceSerialNumber(?string $rawNumber, ?string $dateStr): string
    {
        if (empty($rawNumber)) {
            return '';
        }

        // If it is already in the target format (e.g. 26MAY_ARTS_01769), return it as is
        if (preg_match('/^\d{2}[A-Z]{3}_[A-Z0-9]{4}_\d{5}$/', $rawNumber)) {
            return $rawNumber;
        }

        // Extract the numeric part
        preg_match('/\d+/', $rawNumber, $matches);
        $numPart = $matches[0] ?? '00000';
        $paddedNum = str_pad($numPart, 5, '0', STR_PAD_LEFT);

        // Get the date
        $date = null;
        if ($dateStr) {
            try {
                $date = \Carbon\Carbon::parse($dateStr);
            } catch (\Throwable) {
                // Ignore parsing errors
            }
        }
        if (!$date) {
            $date = now();
        }

        $yy = $date->format('y');
        $mmm = strtoupper($date->format('M'));
        $qqqq = 'ARTS';

        return "{$yy}{$mmm}_{$qqqq}_{$paddedNum}";
    }

    /**
     * Extract the best address from a Xero Addresses array.
     */
    private function formatXeroAddress(array $addresses): string
    {
        return app(\App\Services\XeroService::class)->extractXeroAddress($addresses) ?? '';
    }

    /**
     * Extract phone number from Xero Phones array.
     */
    private function formatXeroPhone(array $phones): string
    {
        return app(\App\Services\XeroService::class)->extractXeroPhone($phones) ?? '';
    }

    /**
     * Convert a number to words (simple implementation).
     */
    private function numberToWords(float $number): string
    {
        $ones = [
            '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
            'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
            'Seventeen', 'Eighteen', 'Nineteen',
        ];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        if ($number == 0) {
            return 'Zero';
        }

        $whole    = (int) floor($number);
        $fraction = round(($number - $whole) * 100);

        $result = $this->convertWholeNumber($whole, $ones, $tens);

        if ($fraction > 0) {
            $result .= ' and ' . $this->convertWholeNumber((int) $fraction, $ones, $tens) . ' Cents';
        }

        return trim($result) . ' Only';
    }

    private function convertWholeNumber(int $number, array $ones, array $tens): string
    {
        if ($number == 0) {
            return '';
        }
        if ($number < 20) {
            return $ones[$number];
        }
        if ($number < 100) {
            return $tens[(int) ($number / 10)] . ($number % 10 ? ' ' . $ones[$number % 10] : '');
        }
        if ($number < 1000) {
            return $ones[(int) ($number / 100)] . ' Hundred' .
                ($number % 100 ? ' and ' . $this->convertWholeNumber($number % 100, $ones, $tens) : '');
        }
        if ($number < 1000000) {
            return $this->convertWholeNumber((int) ($number / 1000), $ones, $tens) . ' Thousand' .
                ($number % 1000 ? ' ' . $this->convertWholeNumber($number % 1000, $ones, $tens) : '');
        }
        if ($number < 1000000000) {
            return $this->convertWholeNumber((int) ($number / 1000000), $ones, $tens) . ' Million' .
                ($number % 1000000 ? ' ' . $this->convertWholeNumber($number % 1000000, $ones, $tens) : '');
        }
        if ($number < 1000000000000) {
            return $this->convertWholeNumber((int) ($number / 1000000000), $ones, $tens) . ' Billion' .
                ($number % 1000000000 ? ' ' . $this->convertWholeNumber($number % 1000000000, $ones, $tens) : '');
        }

        return (string) $number;
    }

    /**
     * Clean and convert a UTF-8 string to Windows-1252 for FPDF compatibility.
     */
    private function cleanPdfString(?string $str): string
    {
        if ($str === null || $str === '') {
            return '';
        }

        // Map common UTF-8 punctuation to ASCII equivalents
        $replacements = [
            "\xE2\x80\x93" => '-',     // en-dash (UTF-8)
            "\xE2\x80\x94" => '-',     // em-dash (UTF-8)
            "\xE2\x80\x98" => "'",     // smart left single quote (UTF-8)
            "\xE2\x80\x99" => "'",     // smart right single quote (UTF-8)
            "\xE2\x80\x9C" => '"',     // smart left double quote (UTF-8)
            "\xE2\x80\x9D" => '"',     // smart right double quote (UTF-8)
            "\xE2\x80\xA2" => '*',     // bullet point (UTF-8)
            "\xC2\xA0"     => ' ',     // non-breaking space (UTF-8)
        ];

        $str = str_replace(array_keys($replacements), array_values($replacements), $str);

        // Convert the rest from UTF-8 to Windows-1252 (transliterating or ignoring unsupported chars)
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $str);
            if ($converted !== false) {
                return $converted;
            }
        }

        return mb_convert_encoding($str, 'Windows-1252', 'UTF-8');
    }

    /**
     * Extract previously saved PDF download modal settings from an Invoice or Estimate.
     */
    public function extractSavedOverrides(Invoice|Estimate $model): array
    {
        $overrides = [];

        if ($model->pdf_payment_mode !== null) {
            $overrides['payment_mode'] = $model->pdf_payment_mode;
        }
        if ($model->pdf_due_days !== null) {
            $overrides['due_days'] = (int) $model->pdf_due_days;
        }
        if ($model->pdf_due_date !== null) {
            $overrides['due_date'] = $model->pdf_due_date->format('Y-m-d');
        }
        if ($model->pdf_reference !== null) {
            $overrides['reference'] = $model->pdf_reference;
        }
        if ($model->pdf_discount_type !== null) {
            $overrides['discount_type'] = $model->pdf_discount_type;
        }
        if ($model->pdf_discount_value !== null) {
            $overrides['discount_value'] = (float) $model->pdf_discount_value;
        }
        if ($model->pdf_additional_info !== null) {
            $overrides['additional_info'] = $model->pdf_additional_info;
        }

        return $overrides;
    }

    /**
     * Resolve PDF overrides from request + saved model settings, persist any submitted
     * PDF form fields onto the model for future reuse, and update client purchaser fields if sent.
     */
    public function resolveAndPersistOverrides(Invoice|Estimate $model, Request $request): array
    {
        $overrides = $this->extractSavedOverrides($model);
        $updates = [];
        $saveSettings = $request->boolean('save_settings');

        if ($request->exists('payment_mode')) {
            $val = $request->input('payment_mode');
            $strVal = $val !== null ? (string) $val : '';
            $overrides['payment_mode'] = $strVal;
            $updates['pdf_payment_mode'] = $strVal;
        }

        if ($request->exists('due_days')) {
            $rawDue = $request->input('due_days');
            if ($rawDue !== null && $rawDue !== '') {
                $dueInt = max(0, (int) $rawDue);
                $overrides['due_days'] = $dueInt;
                $updates['pdf_due_days'] = $dueInt;
            } elseif ($saveSettings) {
                unset($overrides['due_days']);
                $updates['pdf_due_days'] = null;
            }
        }

        if ($request->exists('due_date')) {
            $rawDate = trim((string) $request->input('due_date'));
            $parsedDate = null;
            if ($rawDate !== '') {
                try {
                    $parsedDate = \Carbon\Carbon::createFromFormat('!Y-m-d', $rawDate);
                } catch (\Exception $e) {
                    $parsedDate = null;
                }
            }
            if ($parsedDate) {
                $overrides['due_date'] = $parsedDate->format('Y-m-d');
                $updates['pdf_due_date'] = $parsedDate->format('Y-m-d');
            } elseif ($rawDate === '') {
                // Empty value switches back to "due in N days" mode
                unset($overrides['due_date']);
                $updates['pdf_due_date'] = null;
            }
        }

        if ($request->exists('reference')) {
            $rawRef = $request->input('reference');
            $refStr = $rawRef !== null ? (string) $rawRef : '';
            $overrides['reference'] = $refStr;
            $updates['pdf_reference'] = $refStr;
        }

        if ($request->exists('discount_type')) {
            $dt = $request->input('discount_type') ?: 'none';
            $overrides['discount_type'] = $dt;
            $updates['pdf_discount_type'] = $dt;
            if ($dt === 'none') {
                $overrides['discount_value'] = 0;
                $updates['pdf_discount_value'] = null;
            }
        }

        if ($request->exists('discount_value') && (($overrides['discount_type'] ?? 'none') !== 'none')) {
            $dv = $request->input('discount_value');
            if ($dv !== null && $dv !== '') {
                $dvFloat = max(0, (float) $dv);
                $overrides['discount_value'] = $dvFloat;
                $updates['pdf_discount_value'] = $dvFloat;
            } elseif ($saveSettings) {
                $overrides['discount_value'] = 0;
                $updates['pdf_discount_value'] = null;
            }
        }

        if ($request->exists('additional_info')) {
            $ai = $request->input('additional_info');
            $aiStr = $ai !== null ? (string) $ai : '';
            $overrides['additional_info'] = $aiStr;
            $updates['pdf_additional_info'] = $aiStr;
        }

        if ($request->filled('purchaser_tin')) {
            $overrides['purchaser_tin'] = Client::normalizeTaxNumber((string) $request->input('purchaser_tin')) ?? '';
        }
        if ($request->filled('purchaser_address')) {
            $overrides['purchaser_address'] = trim((string) $request->input('purchaser_address'));
        }
        if ($request->filled('purchaser_phone')) {
            $overrides['purchaser_phone'] = trim((string) $request->input('purchaser_phone'));
        }

        if (!empty($updates)) {
            $model->update($updates);
        }

        $this->applyPurchaserOverridesToClient($model->client, $overrides);

        return $overrides;
    }

    /**
     * Persist purchaser details onto the linked Client when explicitly provided.
     */
    private function applyPurchaserOverridesToClient(?Client $client, array $overrides): void
    {
        if (!$client) {
            return;
        }

        $clientUpdates = [];
        if (!empty($overrides['purchaser_tin']) && $overrides['purchaser_tin'] !== $client->tax_number) {
            $clientUpdates['tax_number'] = $overrides['purchaser_tin'];
        }
        if (!empty($overrides['purchaser_address']) && $overrides['purchaser_address'] !== $client->address) {
            $clientUpdates['address'] = $overrides['purchaser_address'];
        }
        if (!empty($overrides['purchaser_phone']) && $overrides['purchaser_phone'] !== $client->phone) {
            $clientUpdates['phone'] = $overrides['purchaser_phone'];
        }

        if (!empty($clientUpdates)) {
            $client->update($clientUpdates);
        }
    }

    /**
     * Generate raw PDF bytes for an Invoice (supporting Xero detail or preloaded batch payload).
     */
    public function generateInvoicePdfContent(
        Invoice $invoice,
        InvoiceTemplate $template,
        array $overrides = [],
        ?array $preloadedXeroInvoice = null
    ): string {
        $data = null;

        if ($preloadedXeroInvoice !== null) {
            $data = $this->buildDataFromXeroInvoice($preloadedXeroInvoice, $overrides);
        } elseif ($invoice->xero_invoice_id) {
            $xeroService = app(XeroService::class);
            if ($xeroService->isConnected()) {
                try {
                    $xeroInvoice = $xeroService->getInvoiceDetail($invoice->xero_invoice_id);
                    $data = $this->buildDataFromXeroInvoice($xeroInvoice, $overrides);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to fetch Xero invoice detail for PDF, falling back to local: ' . $e->getMessage());
                }
            }
        }

        if ($data !== null && $invoice->client) {
            if (empty($data['purchaser_tin']) && !empty($invoice->client->tax_number)) {
                $data['purchaser_tin'] = $invoice->client->tax_number;
            }
            if (empty($data['purchaser_address']) && !empty($invoice->client->address)) {
                $data['purchaser_address'] = $invoice->client->address;
            }
            if (empty($data['purchaser_phone']) && !empty($invoice->client->phone)) {
                $data['purchaser_phone'] = $invoice->client->phone;
            }
        }

        if ($data === null) {
            $data = $this->buildDataFromLocalInvoice($invoice, $overrides);
        }

        return $this->generate($template, $data);
    }

    /**
     * Generate raw PDF bytes for an Estimate / Quotation.
     */
    public function generateEstimatePdfContent(
        Estimate $estimate,
        InvoiceTemplate $template,
        array $overrides = []
    ): string {
        $data = $this->buildDataFromLocalEstimate($estimate, $overrides);

        return $this->generate($template, $data);
    }

    /**
     * Merge multiple PDF binary strings into a single multi-page PDF.
     *
     * @param  string[]  $pdfContents
     */
    public function mergePdfs(array $pdfContents): string
    {
        $merged = new Fpdi();

        foreach ($pdfContents as $content) {
            if ($content === '') {
                continue;
            }
            $pageCount = $merged->setSourceFile(StreamReader::createByString($content));
            for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                $tplId = $merged->importPage($pageNo);
                $size = $merged->getTemplateSize($tplId);
                $merged->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $merged->useTemplate($tplId);
            }
        }

        return $merged->Output('S');
    }

    /**
     * Build a ZIP archive binary string from an array of ['filename' => string, 'content' => string].
     */
    public function buildZipArchive(array $files): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'aura_pdf_zip_');
        if ($tmpFile === false) {
            throw new \RuntimeException('Unable to allocate temporary file for ZIP archive.');
        }

        try {
            $zip = new \ZipArchive();
            $opened = $zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if ($opened !== true) {
                throw new \RuntimeException('Failed to create ZIP archive.');
            }

            $usedNames = [];
            foreach ($files as $file) {
                $rawName = $this->sanitizeFilename($file['filename'] ?? 'document.pdf');
                if (!str_ends_with(strtolower($rawName), '.pdf')) {
                    $rawName .= '.pdf';
                }

                $name = $rawName;
                $suffix = 2;
                while (isset($usedNames[strtolower($name)])) {
                    $base = substr($rawName, 0, -4);
                    $name = "{$base}_{$suffix}.pdf";
                    $suffix++;
                }
                $usedNames[strtolower($name)] = true;

                $zip->addFromString($name, $file['content']);
            }

            $zip->close();

            $contents = file_get_contents($tmpFile);
            if ($contents === false) {
                throw new \RuntimeException('Failed to read generated ZIP archive.');
            }

            return $contents;
        } finally {
            if (file_exists($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * Sanitize a filename for downloads and ZIP entries.
     */
    public function sanitizeFilename(string $name): string
    {
        $sanitized = preg_replace('/[\/\\\\:*?"<>|\x00-\x1F]+/', '_', trim($name));
        return $sanitized !== '' && $sanitized !== null ? $sanitized : 'document';
    }
}
