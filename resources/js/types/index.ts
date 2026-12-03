export type UserRoleCode = 'administrator' | 'owner' | 'karyawan';

export type TaskStatusCode =
    | 'pending'
    | 'in_progress'
    | 'submitted'
    | 'completed'
    | 'revision';

export type TaskPriorityCode = 'normal' | 'high' | 'urgent';

export type DailyTaskPreview = {
    id: number;
    title: string;
    description?: string | null;
    priority: TaskPriorityCode;
    priority_label: string;
    status: TaskStatusCode;
    status_label: string;
    task_date: string;
    due_time: string | null;
    is_pinned_note?: boolean;
    source_path?: string | null;
    source_label?: string | null;
    assignee_name: string;
    creator_name: string;
    creator_avatar_url?: string | null;
    creator_avatar_preset?: string;
    messages_count: number;
    attachments_count?: number;
    proof_count?: number;
    latest_attachment_url?: string | null;
    latest_attachment_name?: string | null;
};

export type QuickAssigneeOption = {
    id: number;
    name: string;
    email?: string;
    role_label: string;
    avatar_url?: string | null;
    avatar_preset?: string | null;
};

export type PinnedNoteItem = {
    id: number;
    title: string;
    description: string | null;
    priority: TaskPriorityCode;
    priority_label: string;
    status: TaskStatusCode;
    status_label: string;
    task_date: string;
    due_time: string | null;
    creator_name: string;
    creator_avatar_url?: string | null;
    creator_avatar_preset?: string;
    assignee_name: string;
    assignee_email?: string | null;
    assignee_avatar_url?: string | null;
    assignee_avatar_preset?: string;
    is_team: boolean;
    source_path: string | null;
    source_label: string | null;
    messages_count: number;
    attachments_count?: number;
    proof_count?: number;
    unread_count?: number;
    latest_message_preview?: string | null;
    latest_attachment_url?: string | null;
    latest_attachment_name?: string | null;
};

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

export type DashboardPeriod =
    | 'all'
    | 'this_year'
    | 'this_month'
    | '30d'
    | 'today';

export type ReportGranularity = 'daily' | 'monthly' | 'yearly';

export type PeriodChannelStats = {
    orders: number;
    gross: number;
    net: number;
};

export type PeriodReportRow = {
    key: string;
    label: string;
    short_label: string;
    orders_count: number;
    units_sold: number;
    gross_amount: number;
    platform_fee: number;
    net_payout: number;
    avg_order_value: number;
    growth_pct: number | null;
    channels: Record<ChannelCode, PeriodChannelStats>;
};

export type PeriodComparisonBucket = {
    label: string;
    gross: number;
    net: number;
    orders: number;
    prev_gross: number;
    growth_pct: number | null;
};

export type PeriodComparison = {
    daily: PeriodComparisonBucket;
    monthly: PeriodComparisonBucket;
    yearly: PeriodComparisonBucket;
};

export type SharedProps = {
    appName: string;
    auth: {
        user: {
            id: number;
            name: string;
            email: string;
            role: UserRoleCode;
            role_label: string;
            avatar_url?: string | null;
            avatar_preset?: string;
            home_path: string;
            can_view_reports: boolean;
            can_manage_users: boolean;
            can_manage_settings: boolean;
        } | null;
    };
    flash: {
        success: string | null;
        error: string | null;
    };
    navStats: {
        readyToShip: number;
        connectedChannels: number;
        lowStock?: number;
        pendingVips?: number;
        pendingTasks?: number;
        failedSyncs24h?: number;
        failedLogins24h?: number;
    };
    quickTaskAssignees?: QuickAssigneeOption[];
    pinnedNotes?: PinnedNoteItem[];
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
