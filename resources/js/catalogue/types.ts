export type TrackingMode = 'untracked' | 'quantity' | 'serialized';
export type ItemType = 'goods' | 'service';

export interface ReferenceRecord {
    id: number;
    name: string;
    active?: boolean;
    code?: string;
    parent_id?: number | null;
    allows_fractional?: boolean;
}

export interface CatalogueBootstrap {
    currency: string;
    permissions: {
        create: boolean;
        update: boolean;
        deactivate: boolean;
        manageCategories: boolean;
        manageReferenceData: boolean;
        viewPurchasePrices: boolean;
        manageSettings: boolean;
        printStickers: boolean;
    };
    categories: ReferenceRecord[];
    brands: ReferenceRecord[];
    units: ReferenceRecord[];
    taxProfiles: ReferenceRecord[];
    suppliers: ReferenceRecord[];
}

export interface CatalogueVariant {
    id: number;
    sku: string;
    attributes: Record<string, string>;
    identifiers: Array<{ id: number; type: string; value: string; active: boolean }>;
    images: Array<{ id: number; url: string; alt_text: string | null }>;
    sales_price_minor: number;
    purchase_price_minor?: number | null;
    tracking_mode: TrackingMode;
    available_quantity: string | null;
    active: boolean;
}

export interface CatalogueItem {
    id: number;
    type: ItemType;
    name: string;
    model: string | null;
    description: string | null;
    category: { id: number; name: string; path: string };
    brand: { id: number; name: string } | null;
    unit: { id: number; code: string; name: string };
    active: boolean;
    variants: CatalogueVariant[];
}

export interface ApiError {
    message: string;
    code?: string;
    errors?: Record<string, string[]>;
}
