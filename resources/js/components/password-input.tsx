import { Eye, EyeOff } from "lucide-react";
import { type ComponentPropsWithoutRef, useState } from "react";

type PasswordInputProps = Omit<ComponentPropsWithoutRef<"input">, "type"> & {
    wrapperClassName?: string;
};

/** Input kata sandi/rahasia dengan ikon mata untuk membuka atau menyembunyikan teks. */
export function PasswordInput({
    className = "",
    wrapperClassName = "",
    ...props
}: PasswordInputProps) {
    const [visible, setVisible] = useState(false);

    return (
        <div className={`relative ${wrapperClassName}`}>
            <input
                {...props}
                type={visible ? "text" : "password"}
                className={`${className} pr-10`}
            />
            <button
                type="button"
                onClick={() => setVisible((v) => !v)}
                aria-label={
                    visible ? "Sembunyikan kata sandi" : "Tampilkan kata sandi"
                }
                title={
                    visible ? "Sembunyikan kata sandi" : "Tampilkan kata sandi"
                }
                className="absolute inset-y-0 right-2.5 flex items-center text-text-muted transition-colors hover:text-navy"
            >
                {visible ? (
                    <EyeOff className="h-4 w-4" />
                ) : (
                    <Eye className="h-4 w-4" />
                )}
            </button>
        </div>
    );
}
