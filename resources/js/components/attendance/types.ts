export type AttendanceStatus =
    "on_time" | "late" | "excused" | "sick" | "leave" | "field" | "absent";

export type RecordView = {
    id: number;
    user: string | null;
    user_id: number;
    date: string;
    date_label: string;
    status: AttendanceStatus;
    status_label: string;
    mode: "office" | "field" | "wfh";
    check_in: string | null;
    check_out: string | null;
    late_minutes: number;
    work_minutes: number | null;
    early_leave_minutes: number;
    overtime_minutes: number;
    distance: number | null;
    accuracy: number | null;
    zone: "in" | "gray" | "out" | "none" | null;
    mock: boolean | null;
    source: "android" | "browser" | null;
    office_network: boolean | null;
    location: string | null;
    ai_status:
        "verified" | "needs_review" | "rejected" | "manual_fallback" | null;
    ai_score: number | null;
    ai_logo: boolean | null;
    ai_face: boolean | null;
    ai_spoof: boolean | null;
    ai_summary: string | null;
    ai_text_required: string | null;
    ai_text_read: string | null;
    ai_text_match: boolean | null;
    ai_marker_used?: "utama" | "kedua" | null;
    ai_alt_found?: Record<string, boolean> | null;
    ai_alt_min?: number | null;
    evidence: { score: number; location: number; text: number } | null;
    point: { lat: number; lng: number } | null;
    office: { name: string; lat: number; lng: number; radius: number } | null;
    ai_photo_match: boolean | null;
    ai_photo_min: number | null;
    ai_strict: boolean;
    references: string[];
    late_heavy: boolean;
    live: {
        lat: number;
        lng: number;
        zone: string | null;
        distance: number | null;
        accuracy: number | null;
        at: string;
    } | null;
    failed_attempts: number;
    device_state?: "ok" | "first" | "new" | "missing" | "shared" | null;
    device_label?: string | null;
    /** Nama akun lain yang memakai HP yang sama, hanya untuk peninjau. */
    device_shared_with?: string[];
    has_device?: boolean;
    face_same?: boolean | null;
    challenge?: string | null;
    gesture_done?: boolean | null;
    device_registered?: boolean;
    face_set?: boolean;
    checkout_zone?: "in" | "gray" | "out" | "none" | null;
    checkout_distance?: number | null;
    out_zone_minutes?: number;
    gps_off_minutes?: number;
    review_status: "approved" | "pending" | "rejected";
    review_reasons: string[];
    review_note: string | null;
    note: string | null;
    is_manual: boolean;
    photo_in: string | null;
    photo_out: string | null;
};

export type RequestView = {
    id: number;
    user: string | null;
    user_id: number;
    attachment_kind: "pdf" | "image" | null;
    created_at: string | null;
    type: "excused" | "sick" | "leave" | "field";
    type_label: string;
    start_date: string;
    end_date: string;
    range_label: string;
    reason: string;
    status: "pending" | "approved" | "rejected";
    decider: string | null;
    decision_note: string | null;
    attachment_url: string | null;
};

export type MonthStat = {
    user_id: number;
    name: string;
    workdays: number;
    expected: number;
    on_time: number;
    late: number;
    field: number;
    off: number;
    absent: number;
    avg_late_minutes: number;
    total_late_minutes: number;
    missing_checkout: number;
    near_deadline: number;
    ai_flags: number;
    pending_review: number;
    overtime_minutes: number;
    streak: number;
    score: number | null;
};

export type Rules = {
    start_time: string;
    end_time: string;
    grace_minutes: number;
    require_gps: boolean;
    max_accuracy_m: number;
    allow_field_mode: boolean;
    checkout_photo: boolean;
    require_logo_ai: boolean;
    marker_rule: "any" | "all";
    evidence_min_score: 60 | 100;
    require_face: boolean;
    late_alert_minutes: number;
    late_warning_limit: number;
    live_tracking: boolean;
    gamification_enabled: boolean;
    locations: {
        id: number;
        name: string;
        lat: number;
        lng: number;
        radius: number;
        marker: string;
        text: string | null;
        alt_texts?: string[];
        alt_min?: number;
        address: string | null;
    }[];
};

export type Schedule = { start: string; end: string; grace: number };

export type AlertState = "late" | "late_missing" | null;

export type WarningView = {
    id: number;
    user_id: number;
    user: string | null;
    period: string;
    count: number;
    threshold: number;
    total_minutes: number;
    message: string;
    ai_summary: string | null;
    at: string | null;
};

export type AccumulationTotals = {
    late: number;
    late_minutes: number;
    late_heavy: number;
    on_time: number;
    absent: number;
    excused: number;
    sick: number;
    leave: number;
    field: number;
    missing_checkout: number;
    warnings: number;
};

export type AccumulationRow = {
    user_id: number;
    name: string;
    month: AccumulationTotals;
    year: AccumulationTotals;
    over_limit: boolean;
    limit: number;
};

export type LivePerson = {
    user_id: number;
    name: string;
    state: "none" | "off" | "tracking" | "done";
    status: AttendanceStatus | null;
    status_label: string | null;
    late_minutes: number;
    check_in: string | null;
    check_out: string | null;
    point: { lat: number; lng: number } | null;
    live: boolean;
    zone: string | null;
    distance: number | null;
    accuracy: number | null;
    source: string | null;
    at: string | null;
    age_seconds: number | null;
    stale: boolean;
    alert: AlertState;
};

export type LiveBoard = {
    now: string;
    interval: number;
    stale_seconds: number;
    tracking_enabled: boolean;
    offices: {
        id: number;
        name: string;
        lat: number;
        lng: number;
        radius: number;
    }[];
    people: LivePerson[];
};

export type StoryEvent = {
    at: string | null;
    kind:
        | "request"
        | "late_start"
        | "alert"
        | "in"
        | "exit"
        | "enter"
        | "mock"
        | "warning"
        | "out"
        | "absent"
        | "empty";
    title: string;
    detail: string;
    photo?: string | null;
    zone?: string | null;
    heavy?: boolean;
    attachment_url?: string | null;
    point?: { lat: number; lng: number };
};

export type StoryData = {
    user_id: number;
    name: string;
    date: string;
    date_label: string;
    status_label: string | null;
    events: StoryEvent[];
    path: { lat: number; lng: number; at: string }[];
    office: { name: string; lat: number; lng: number; radius: number } | null;
};

export type RecapDay = {
    date: string;
    day: string;
    date_label: string;
    check_in: string | null;
    check_out: string | null;
    photo_in: string | null;
    photo_out: string | null;
    out_flag?: boolean;
    work_minutes: number | null;
    state: string;
    label: string;
    late_minutes: number;
    mode: string | null;
    location: string | null;
    review: boolean;
};

export type RecapData = {
    user_id: number;
    name: string;
    month: string;
    month_label: string;
    prev: string;
    next: string | null;
    summary: {
        present: number;
        on_time: number;
        late: number;
        late_minutes: number;
        leave: number;
        absent: number;
        no_checkout: number;
        work_minutes: number;
    };
    days: RecapDay[];
};

export type PetSpecies =
    | "cat"
    | "shiba"
    | "fox"
    | "dragon"
    | "owl"
    | "panda"
    | "rabbit"
    | "lion";
export type PetAccessory = string;
export type PetMood = "happy" | "rest" | "waiting" | "hungry" | "sleepy" | "sick";
export type PetHealth = "egg" | "full" | "hungry" | "sick" | "recovered";

export type PetBadge = {
    species: PetSpecies;
    species_label: string;
    accessory: PetAccessory;
    pet_name: string;
};

export type EggStage = "warm" | "cracking" | "almost" | "ready" | "hatched";

export type PetProfile = {
    hatched: boolean;
    hatched_label: string | null;
    hatch_days: number;
    hatch_target_days: number;
    hatch_ready: boolean;
    egg_stage: EggStage;
    species: PetSpecies;
    species_label: string;
    pet_name: string;
    accessory: PetAccessory;
    xp: number;
    month_points: number;
    coins: number;
    coins_earned: number;
    level: number;
    level_title: string;
    level_min_xp: number;
    next_level_xp: number | null;
    progress_pct: number;
    mood: PetMood;
    mood_label: string;
    health?: PetHealth;
    energy: number;
    speech: string;
    fed_today: boolean;
    free_feed_today: boolean;
    feed_cost: number;
    feast_cost: number;
    porridge_available?: boolean;
    food: { icon: string; daily: string; feast: string } | null;
    feed_count: number;
    streak: number;
    can_preview_states?: boolean;
    badges: { key: string; label: string; hint: string; earned: boolean }[];
    accessories: {
        key: PetAccessory;
        label: string;
        cost: number;
        unlocked: boolean;
        equipped: boolean;
        can_buy: boolean;
    }[];
};

export type LeaderboardRow = {
    rank: number;
    user_id: number;
    name: string;
    avatar_url: string | null;
    avatar_preset: string;
    species: PetSpecies;
    species_label: string;
    pet_name: string;
    accessory: PetAccessory;
    level: number;
    level_title: string;
    month_points: number;
    streak: number;
    score: number | null;
};

export type ExcelExportMeta = {
    enabled: boolean;
    owner_enabled: boolean;
    employee_enabled: boolean;
    period_label: string;
    from: string;
    to: string;
};

export type MeData = {
    today: RecordView | null;
    today_label: string;
    workday: boolean;
    holiday: string | null;
    leave: string | null;
    schedule: Schedule;
    stats: MonthStat | null;
    pet: PetProfile | null;
    leaderboard: LeaderboardRow[];
    alert: AlertState;
    alert_at: string;
    live: boolean;
    warnings: WarningView[];
    history: RecordView[];
    requests: RequestView[];
    checkout_fixes?: CheckoutFixCandidate[];
    excel_export?: ExcelExportMeta;
};

/** Hari yang lupa absen pulang dan bisa diajukan jam pulangnya. */
export type CheckoutFixCandidate = {
    record_id: number;
    date: string;
    date_label: string;
    check_in: string;
    schedule_end: string;
    request: {
        status: "pending" | "approved" | "rejected";
        time: string;
        note: string | null;
    } | null;
};

/** Pengajuan jam pulang yang menunggu keputusan Owner. */
export type CheckoutFixPending = {
    id: number;
    user: string | null;
    date_label: string;
    check_in: string | null;
    check_out: string;
    reason: string;
    created_at: string | null;
};

/** HP absen dan foto acuan wajah satu karyawan di Kontrol. */
export type SecurityPerson = {
    id: number;
    name: string;
    device_label: string | null;
    device_at: string | null;
    face_url: string | null;
    face_at: string | null;
};

export type TeamData = {
    date: string;
    date_label: string;
    workday: boolean;
    holiday: string | null;
    board: {
        user_id: number;
        name: string;
        avatar_url?: string | null;
        avatar_preset?: string | null;
        pet_badge?: PetBadge | null;
        status: AttendanceStatus | null;
        late_minutes: number;
        review_status: string | null;
        alert?: AlertState;
        record: RecordView | null;
    }[];
    recap: string;
    pending: RecordView[];
    requests: RequestView[];
    recent_requests: RequestView[];
    stats: MonthStat[];
    patterns: {
        weekday_late: { day: string; count: number }[];
        trends: {
            name: string;
            score: number;
            before: number;
            change: number;
        }[];
        anomalies: string[];
    };
    ai_summary: { ringkasan: string; poin: string[]; at: string } | null;
    ai_ready: boolean;
    weights: Record<string, number>;
    can_decide: boolean;
    /** False untuk pemegang izin Lihat absensi tim: hanya melihat, tanpa antrean review. */
    can_review?: boolean;
    late_alert_minutes: number;
    late_warning_limit: number;
    live_tracking: boolean;
    accumulation: AccumulationRow[];
    warnings: WarningView[];
    leaderboard: LeaderboardRow[];
    focus_user: number | null;
    checkout_fixes?: CheckoutFixPending[];
    can_secure?: boolean;
    excel_export?: ExcelExportMeta;
};

export type ControlSettings = {
    start_time: string;
    end_time: string;
    grace_minutes: number;
    work_days: number[];
    require_gps: boolean;
    max_accuracy_m: number;
    gray_zone_review: boolean;
    allow_field_mode: boolean;
    office_ips: string;
    require_logo_ai: boolean;
    ai_pass_score: number;
    ai_review_score: number;
    ai_fail_action: "reject" | "review";
    anti_spoof: boolean;
    marker_rule: "any" | "all";
    evidence_min_score: 60 | 100;
    require_face: boolean;
    checkout_photo: boolean;
    checkout_ai?: boolean;
    notify_enabled: boolean;
    reminder_in: string;
    recap_time: string;
    reminder_out: string;
    photo_retention_days: number;
    late_alert_minutes: number;
    late_warning_limit: number;
    live_tracking: boolean;
    ai_strict: boolean;
    photo_match_min: number;
    gamification_enabled: boolean;
    device_lock: boolean;
    face_match: boolean;
    liveness_challenge: boolean;
    mock_action: "reject" | "review";
    require_app: boolean;
    out_zone_alert_minutes: number;
    gps_off_alert_minutes: number;
    field_monthly_limit: number;
    excel_export_owner: boolean;
    excel_export_employee: boolean;
    excel_cutoff_start_day: number;
    excel_cutoff_end_day: number;
    fine_late_per_hour: number;
    fine_absent_per_day: number;
};

export type ControlData = {
    settings: ControlSettings;
    locations: {
        id: number;
        name: string;
        address: string | null;
        lat: number;
        lng: number;
        radius: number;
        marker: string;
        text: string | null;
        alt_texts?: string[];
        alt_min?: number;
        is_active: boolean;
        reference_url: string | null;
        references: { index: number; url: string }[];
    }[];
    holidays: { id: number; date: string; label: string; name: string }[];
    people: {
        id: number;
        name: string;
        role: string;
        subject: boolean;
        required: "default" | "yes" | "no";
        start: string | null;
        end: string | null;
        fine_late_per_hour?: number | null;
        fine_absent_per_day?: number | null;
    }[];
    excel_period?: ExcelExportMeta;
    security?: SecurityPerson[];
    disk_bytes: number;
    ai_available: boolean;
    my_ip: string | null;
    retention_choices: number[];
    statuses: Record<AttendanceStatus, string>;
};

export type PageProps = {
    tab: "saya" | "tim" | "kontrol";
    tabs: ("saya" | "tim" | "kontrol")[];
    month: string;
    serverNow: string;
    access: {
        review: boolean;
        team?: boolean;
        manage: boolean;
        subject: boolean;
        admin: boolean;
    };
    rules: Rules;
    me: MeData | null;
    team: TeamData | null;
    control: ControlData | null;
};
