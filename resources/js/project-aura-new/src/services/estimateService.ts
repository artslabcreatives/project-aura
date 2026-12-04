import { api } from './api';
import { Estimate } from '@/types/estimate';

export const estimateService = {
	getAll: async (clientId?: number | string): Promise<Estimate[]> => {
		const { data } = await api.get('/estimates', {
			params: clientId ? { client_id: clientId } : undefined,
		});
		return data;
	},

	getById: async (id: number | string): Promise<Estimate> => {
		const { data } = await api.get(`/estimates/${id}`);
		return data;
	},

	create: async (estimate: Omit<Estimate, 'id' | 'created_at' | 'updated_at' | 'client'>): Promise<Estimate> => {
		const { data } = await api.post('/estimates', estimate);
		return data;
	},

	update: async (id: number | string, estimate: Partial<Estimate>): Promise<Estimate> => {
		const { data } = await api.put(`/estimates/${id}`, estimate);
		return data;
	},

	delete: async (id: number | string): Promise<void> => {
		await api.delete(`/estimates/${id}`);
	},

	updateStatus: async (id: number | string, status: Estimate['status']): Promise<Estimate> => {
		const { data } = await api.put(`/estimates/${id}/status`, { status });
		return data;
	},

	convertToProject: async (id: number | string): Promise<{ project_id: number }> => {
		const { data } = await api.post(`/estimates/${id}/convert-to-project`, {});
		return data;
	},

	/** Trigger a manual sync of Xero Quotes into local estimates. */
	syncFromXero: async (): Promise<{ message: string; created: number; updated: number; skipped: number }> => {
		const { data } = await api.post('/xero/sync', {});
		return data;
	},

	/** Return Xero connection status. */
	xeroStatus: async (): Promise<{ connected: boolean; tenant_name?: string; token_is_expired?: boolean }> => {
		const { data } = await api.get('/xero/status');
		return data;
	},

	/** Get the Xero OAuth2 authorisation URL. */
	xeroAuthUrl: async (): Promise<{ url: string }> => {
		const { data } = await api.get<{ url: string }>('/xero/auth-url');
		return data;
	},

	/** Download dynamic PDF quotation for an estimate. */
	downloadPdf: async (
		id: number | string,
		paymentMode?: string,
		additionalInfo?: string,
		reference?: string,
		dueDays?: string,
		discountType?: string,
		discountValue?: number | string,
		filename = 'estimate.pdf',
		purchaserDetails?: {
			tin?: string;
			address?: string;
			phone?: string;
		},
		saveSettings = false,
		dueDate?: string
	): Promise<void> => {
		const params: Record<string, string> = {};
		if (saveSettings) {
			params.save_settings = '1';
			params.payment_mode = paymentMode ?? '';
			params.additional_info = additionalInfo ?? '';
			params.reference = reference ?? '';
			params.due_days = dueDays ?? '';
			params.due_date = dueDate ?? '';
			params.discount_type = discountType || 'none';
			params.discount_value =
				discountType && discountType !== 'none' && discountValue !== undefined
					? String(discountValue)
					: '';
		} else {
			if (paymentMode) params.payment_mode = paymentMode;
			if (additionalInfo) params.additional_info = additionalInfo;
			if (reference) params.reference = reference;
			if (dueDays) params.due_days = dueDays;
			if (dueDate) params.due_date = dueDate;
			if (discountType && discountType !== 'none') params.discount_type = discountType;
			if (discountValue !== undefined && discountValue !== '') params.discount_value = String(discountValue);
		}
		if (purchaserDetails?.tin) params.purchaser_tin = purchaserDetails.tin;
		if (purchaserDetails?.address) params.purchaser_address = purchaserDetails.address;
		if (purchaserDetails?.phone) params.purchaser_phone = purchaserDetails.phone;

		const response = await api.get(`/estimates/${id}/download-pdf`, {
			params,
			responseType: 'blob',
		});
		const url = window.URL.createObjectURL(new Blob([response.data], { type: 'application/pdf' }));
		const link = document.createElement('a');
		link.href = url;
		link.setAttribute('download', filename);
		document.body.appendChild(link);
		link.click();
		link.remove();
		window.URL.revokeObjectURL(url);
	},

	/** Bulk download multiple estimate quotations as ZIP or combined PDF. */
	bulkDownloadPdf: async (ids: number[], format: 'zip' | 'pdf' = 'zip'): Promise<void> => {
		const response = await api.post(
			'/estimates/bulk-download-pdf',
			{ ids, format },
			{ responseType: 'blob' }
		);
		const mimeType = format === 'pdf' ? 'application/pdf' : 'application/zip';
		const disposition = response.headers?.['content-disposition'] as string | undefined;
		const match = disposition?.match(/filename\*?=(?:UTF-8'')?"?([^";\n]+)"?/i);
		const filename = match?.[1] || `Quotations.${format}`;

		const url = window.URL.createObjectURL(new Blob([response.data], { type: mimeType }));
		const link = document.createElement('a');
		link.href = url;
		link.setAttribute('download', filename);
		document.body.appendChild(link);
		link.click();
		link.remove();
		window.URL.revokeObjectURL(url);
	},
};
