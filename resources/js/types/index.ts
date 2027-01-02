export type UserRoleCode = "administrator" | "owner" | "karyawan";

export type TaskStatusCode =
    "pending" | "in_progress" | "submitted" | "completed" | "revision";

export type TaskPriorityCode = "normal" | "high" | "urgent";

export type DailyTaskPreview = {
    id: number;
    title: string;
    description?: string | null;
    category?: string | null;
    priority: TaskPriorityCode;
    priority_label: string;
    status: TaskStatusCode;
    status_label: string;
    task_date: string;
    due_time: string | null;
    is_overdue?: boolean;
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

export type QuickGroupOption = {
    id: number;
    title: string;
    member_count?: number | null;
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

export type ChannelCode = "web_junso" | "shopee" | "tiktok" | "offline_event";

export type UnifiedOrderStatus =
    | "unpaid"
    | "ready_to_ship"
    | "processing"
    | "shipped"
    | "completed"
    | "cancelled";

export type RfmSegment =
    | "champions"
    | "loyal_vip"
    | "potential_loyalist"
    | "at_risk"
    | "hibernating"
    | "new";

export type DashboardPeriod =
    "all" | "this_year" | "this_month" | "30d" | "today";

export type ReportGranularity = "daily" | "monthly" | "yearly";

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

export type SystemAlertItem = {
    id: number;
    code: string;
    severity: "critical" | "warning" | "info";
    title: string;
    message: string;
    action_hint: string | null;
    action_url: string | null;
    status: "open" | "resolved";
    occurrences: number;
    channel_id: number | null;
    channel_code: string | null;
    channel_name: string;
    first_occurred_at: string | null;
    last_occurred_at: string | null;
    notified_at: string | null;
    resolved_at: string | null;
    resolver_name: string | null;
    resolution_note: string | null;
};

export type AdminAlertsSummary = {
    open_count: number;
    critical_count: number;
    warning_count: number;
    checked_at: string;
    alerts: SystemAlertItem[];
};

export type StockAlertItem = {
    id: number;
    sku: string;
    name: string;
    stock: number;
    threshold: number;
    status: "out_of_stock" | "low_stock";
};

export type StockAlertsSummary = {
    out_of_stock_count: number;
    low_stock_count: number;
    total_count: number;
    items: StockAlertItem[];
};

export type ApiConnectionItem = {
    key: string;
    name: string;
    group: "store" | "social" | "ai" | string;
    configured: boolean;
    connected: boolean;
    status: "connected" | "needs_oauth" | "not_configured" | "token_expired" | "sync_error" | string;
    status_label: string;
    detail: string;
    action_url: string;
    action_label: string;
    optional?: boolean;
};

export type ApiConnectionStatusSummary = {
    total: number;
    connected_count: number;
    disconnected_count: number;
    all_connected: boolean;
    disconnected_names: string[];
    items: ApiConnectionItem[];
    /** Integrasi tambahan yang ditampilkan tanpa memicu peringatan. */
    optional_items?: ApiConnectionItem[];
};

export type PermissionCode =
    | "products.edit"
    | "stock.manage"
    | "orders.manage"
    | "warehouse.manage"
    | "sales.manage"
    | "finance.manage"
    | "affiliate_forms.edit"
    | "orders.event_input"
    | "ai_marketing.run"
    | "live_schedule.manage"
    | "content_planner.manage"
    | "schedule.manage"
    | "affiliate.auto_chat"
    | "attendance.manage"
    | "attendance.review"
    | "attendance.view"
    | "activity.view_all";

export type PermissionOption = {
    value: PermissionCode;
    label: string;
    description: string;
};

export type ActivityItem = {
    id: number;
    module: string;
    action?: string | null;
    message: string;
    actor: string;
    actor_role: string | null;
    link: string | null;
    unread: boolean;
    created_at: string | null;
};

export type ActivityFeedData = { unread: number; items: ActivityItem[] };

export type ActivityLogKind = "baru" | "edit" | "hapus" | "lain";

export type ActivityLogItem = {
    id: number;
    kind: ActivityLogKind;
    module: string;
    message: string;
    actor: string;
    actor_role: string | null;
    link: string | null;
    created_at: string | null;
};

export type ActivityLogActor = { id: number; name: string; role: string };

export type RecordHistoryEvent = "created" | "updated" | "deleted";

export type RecordHistoryItem = {
    id: number;
    type: string;
    type_label: string;
    record_id: number;
    label: string | null;
    event: RecordHistoryEvent;
    actor: string;
    fields: Array<{ field: string; old: string | null; new: string | null }>;
    created_at: string | null;
};

export type SharedProps = {
    /** Notifikasi perubahan data oleh pengguna lain. */
    activity?: ActivityFeedData;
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
            pet_badge?: {
                species: string;
                species_label: string;
                accessory: string;
                pet_name: string;
            } | null;
            home_path: string;
            can_view_reports: boolean;
            can_manage_users: boolean;
            can_manage_settings: boolean;
            wa_group_cs?: boolean;
            /** Pusat Panduan: welcome true untuk akun baru; release_seen versi Yang baru terakhir yang sudah tampil. */
            guide?: { welcome: boolean; release_seen: string | null };
            /** Izin ubah data yang dimiliki (diberikan Administrator). */
            permissions?: PermissionCode[];
            /** Izin yang bisa diminta untuk peran ini. */
            permission_options?: PermissionOption[];
        } | null;
    };
    flash: {
        success: string | null;
        error: string | null;
        /** Perubahan ditolak karena belum punya izin ini. */
        access_required?: PermissionCode | null;
        created_task_id?: number | null;
        created_task_ids?: number[] | null;
    };
    /** Identitas asisten chat, diatur Administrator di Setelan API. */
    assistant?: {
        name: string;
        avatar_url: string | null;
        ai: boolean;
        briefing_time?: string;
    };
    navStats: {
        readyToShip: number;
        connectedChannels: number;
        lowStock?: number;
        pendingVips?: number;
        pendingTasks?: number;
        unreadTeamUpdates?: number;
        failedSyncs24h?: number;
        failedLogins24h?: number;
        assistantReports?: number;
        accessRequests?: number;
        passwordHelp?: number;
        openSystemAlerts?: number;
        aiAttention?: number;
        webChatWaiting?: number;
    };
    adminAlerts?: AdminAlertsSummary | null;
    stockAlerts?: StockAlertsSummary | null;
    apiConnectionStatus?: ApiConnectionStatusSummary | null;
    quickTaskAssignees?: QuickAssigneeOption[];
    quickChatGroups?: QuickGroupOption[];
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
