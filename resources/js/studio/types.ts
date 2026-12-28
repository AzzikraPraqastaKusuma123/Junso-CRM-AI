export type SharedProps = {
    auth: { user: { name: string; role: string; home: string } | null };
    crmUrl: string;
    flash: { error?: string | null };
    claude: {
        status: "belum" | "menunggu" | "tersambung";
        required: boolean;
    } | null;
};
