export interface ProjectProfitability {
	revenue: number;
	cost: number;
	profit: number;
	profitMarginPercentage: number;
}

export interface TaskProfitabilityBreakdown {
	taskId: number;
	taskName: string;
	estimatedHours: number;
	actualHours: number;
	hourlyRate: number;
	estimatedCost: number;
	actualCost: number;
	variance: number;
	efficiencyPercentage: number;
}

export interface ClientProfitability {
	clientId: number;
	totalProjects: number;
	totalRevenue: number;
	totalCost: number;
	totalProfit: number;
	profitMarginPercentage: number;
	projects: Array<{
		id: number;
		name: string;
		revenue: number;
		cost: number;
		profit: number;
		profitMargin: number;
		isInternalProject?: boolean;
	}>;
}

export type InvoiceSource = 'manual' | 'xero';

export interface Invoice {
	id: number;
	source: InvoiceSource;
	projectId?: number;
	clientId?: number;
	invoiceNumber?: string;
	invoiceType?: string;
	status?: string;
	amount?: number;
	currency: string;
	issuedAt?: string;
	dueDate?: string;
	xeroInvoiceId?: string;
	xeroStatus?: string;
	description?: string;
	createdAt: string;
	updatedAt: string;
	project?: {
		id: number;
		name: string;
	};
	client?: {
		id: number;
		companyName: string;
	};
	invoiceDocument?: string;
	isPhysicalInvoice?: boolean;
	courierTrackingNumber?: string;
	courierDeliveryStatus?: string;
	pdfPaymentMode?: string | null;
	pdfDueDays?: number | null;
	pdfDueDate?: string | null;
	pdfReference?: string | null;
	pdfDiscountType?: string | null;
	pdfDiscountValue?: number | null;
	pdfAdditionalInfo?: string | null;
}

export interface InvoiceInfo {
	projectId: number;
	projectName: string;
	invoiceNumber: string;
	amount: number;
	currency: string;
	isPhysical: boolean;
	deliveryStatus: string;
	isPaid: boolean;
}

export interface InvoiceSummary {
	totalInvoiced: number;
	totalPaid: number;
	totalOutstanding: number;
	pendingCount: number;
	completedCount: number;
	pendingInvoices: InvoiceInfo[];
	completedInvoices: InvoiceInfo[];
}

export interface ProjectStatusBreakdown {
	totalProjects: number;
	statusCounts: Record<string, number>;
	statusPercentages: Record<string, number>;
}

export interface ClientFinancialDashboard {
	clientId: number;
	clientName: string;
	profitability: ClientProfitability;
	invoices: InvoiceSummary;
	projectStatus: ProjectStatusBreakdown;
}

export interface FinancialAggregation {
	totalClients: number;
	totalRevenue: number;
	totalCost: number;
	totalProfit: number;
	totalInvoiced: number;
	totalOutstanding: number;
	clientsBreakdown: Array<{
		clientId: number;
		clientName: string;
		revenue: number;
		profit: number;
		profitMargin: number;
		outstandingInvoices: number;
	}>;
}

export interface XeroStatus {
	connected: boolean;
	tenantId?: string;
	tokenExpiresAt?: string;
	lastSyncedAt?: string;
}
