import { AlertTriangle, Home, RefreshCw } from "lucide-react";
import { Component, type ErrorInfo, type ReactNode } from "react";

type Props = {
    children: ReactNode;
    /** Mode ringkas untuk panel/widget agar tidak merusak halaman utama. */
    compact?: boolean;
    /** Nama bagian yang ditampilkan di pesan pemulihan. */
    sectionName?: string;
    /** Ubah kunci (mis. URL halaman) agar boundary otomatis pulih saat navigasi. */
    resetKey?: string;
};

type State = {
    hasError: boolean;
    errorMessage: string;
};

export class ErrorBoundary extends Component<Props, State> {
    public state: State = {
        hasError: false,
        errorMessage: "",
    };

    public static getDerivedStateFromError(error: Error): State {
        return {
            hasError: true,
            errorMessage: error?.message || "Kesalahan tampilan tidak terduga.",
        };
    }

    public componentDidCatch(error: Error, info: ErrorInfo) {
        if (typeof console !== "undefined") {
            console.error(
                `[JUNSO UI ErrorBoundary${this.props.sectionName ? `: ${this.props.sectionName}` : ""}]`,
                error,
                info.componentStack,
            );
        }
    }

    public componentDidUpdate(prevProps: Props) {
        if (this.state.hasError && prevProps.resetKey !== this.props.resetKey) {
            this.setState({ hasError: false, errorMessage: "" });
        }
    }

    private handleRetry = () => {
        this.setState({ hasError: false, errorMessage: "" });
    };

    public render() {
        if (!this.state.hasError) {
            return this.props.children;
        }

        if (this.props.compact) {
            return (
                <div
                    role="alert"
                    className="rounded-[10px] border border-danger/30 bg-rose-50/70 p-3.5 text-text-primary"
                >
                    <div className="flex items-start gap-2.5">
                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-danger" />
                        <div className="min-w-0 flex-1">
                            <p className="text-[13px] font-semibold text-text-primary">
                                {this.props.sectionName
                                    ? `${this.props.sectionName} mengalami kendala tampilan`
                                    : "Bagian ini mengalami kendala tampilan"}
                            </p>
                            <p className="mt-0.5 text-[12px] text-text-secondary">
                                Data Anda tetap aman. Tekan Coba lagi atau muat
                                ulang halaman bila kendala berlanjut.
                            </p>
                            <div className="mt-2.5 flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    onClick={this.handleRetry}
                                    className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-[12.5px] font-medium text-white hover:bg-navy-hover"
                                >
                                    <RefreshCw className="h-3.5 w-3.5" />
                                    Coba lagi
                                </button>
                                <button
                                    type="button"
                                    onClick={() => window.location.reload()}
                                    className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[12.5px] font-medium text-text-primary hover:bg-surface-muted"
                                >
                                    Muat ulang halaman
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            );
        }

        return (
            <div className="flex min-h-[60vh] items-center justify-center bg-surface-muted p-4">
                <div
                    role="alert"
                    className="w-full max-w-md rounded-[10px] border border-border-subtle bg-surface p-6 text-center"
                >
                    <div className="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-rose-50 text-danger">
                        <AlertTriangle className="h-5 w-5" />
                    </div>
                    <h1 className="mt-3.5 text-[17px] font-semibold text-text-primary">
                        Terjadi kendala pada tampilan halaman
                    </h1>
                    <p className="mt-1.5 text-[13px] leading-relaxed text-text-secondary">
                        Data di server tetap aman. Anda bisa mencoba membuka
                        ulang tampilan ini atau kembali ke Beranda.
                    </p>
                    <div className="mt-5 flex flex-wrap items-center justify-center gap-2">
                        <button
                            type="button"
                            onClick={this.handleRetry}
                            className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg bg-navy px-4 text-[13px] font-medium text-white hover:bg-navy-hover"
                        >
                            <RefreshCw className="h-4 w-4" />
                            Coba lagi
                        </button>
                        <button
                            type="button"
                            onClick={() => window.location.reload()}
                            className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-4 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                        >
                            Muat ulang
                        </button>
                        <a
                            href="/"
                            className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-4 text-[13px] font-medium text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                        >
                            <Home className="h-4 w-4" />
                            Beranda
                        </a>
                    </div>
                </div>
            </div>
        );
    }
}
