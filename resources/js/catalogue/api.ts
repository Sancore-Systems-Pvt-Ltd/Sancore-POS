import axios, { AxiosError } from 'axios';
import type { ApiError, CatalogueItem } from './types';

export async function searchItems(params: Record<string, string | number>): Promise<{ data: CatalogueItem[]; total: number }> {
    const response = await axios.get<{ data: CatalogueItem[]; meta: { total: number } }>('/catalogue/items', { params });
    return { data: response.data.data, total: response.data.meta.total };
}

export async function createItem(payload: unknown): Promise<CatalogueItem> {
    const response = await axios.post<{ data: CatalogueItem }>('/catalogue/items', payload);
    return response.data.data;
}

export async function setItemStatus(id: number, active: boolean, reason: string): Promise<void> {
    await axios.patch(`/catalogue/items/${id}/status`, { active, reason });
}

export function errorMessage(error: unknown): string {
    const response = (error as AxiosError<ApiError>).response?.data;
    if (response?.errors) {
        return Object.values(response.errors).flat()[0] ?? response.message;
    }
    return response?.message ?? 'The catalogue request could not be completed.';
}
