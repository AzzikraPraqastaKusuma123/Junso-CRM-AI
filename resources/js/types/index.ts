export type ChannelCode = 'web_junso' | 'shopee' | 'tiktok';

export type UnifiedOrderStatus =
    | 'unpaid'
    | 'ready_to_ship'
    | 'processing'
    | 'shipped'
    | 'completed'
    | 'cancelled';

export type RfmSegment =
    | 'champions'
    | 'loyal_vip'
    | 'potential_loyalist'
    | 'at_risk'
    | 'hibernating'
    | 'new';

export type SharedProps = {
    appName: string;
    auth: {
        user: {
            id: number;
            name: string;
            email: string;
        } | null;
    };
    flash: {
        success: string | null;
        error: string | null;
    };
    navStats: {
        readyToShip: number;
        connectedChannels: number;
    };
    [key: string]: unknown;
};

export type PaginatorLink = {
    url: string | null;
    label: string;
    active: boolean;
};

export type Paginated<T> = {
    data: T[];
    links: PaginatorLink[];
    current_page: number;
    last_page: number;
    total: number;
};

export type ExecutiveSummary = {
    provider: string;
    headline: string;
    highlights: string[];
    action_items: string[];
};

export type CustomerInsight = {
    provider: string;
    model: string;
    summary: string;
    next_best_action: string;
    product_recommendations: string[];
    whatsapp_script: string;
};
