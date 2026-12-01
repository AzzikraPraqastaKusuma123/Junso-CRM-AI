import { QRCodeSVG } from 'qrcode.react';

/** Format nomor kartu jadi kelompok 4 digit (mis. 0123 4567 8901). */
function formatMemberNo(no: string): string {
    return no.replace(/(.{4})/g, '$1 ').trim();
}

/** Format masa berlaku jadi "JANUARY 2027". */
function formatExpiration(iso: string | null): string {
    if (!iso) {
        return '—';
    }

    return new Date(iso)
        .toLocaleDateString('en-US', { month: 'long', year: 'numeric' })
        .toUpperCase();
}

/**
 * Kartu keanggotaan Junso Skin Club bergaya kartu fisik: navy, nama, nomor,
 * tipe, status, masa berlaku, dan QR (berisi nomor kartu).
 */
export default function MembershipCard({
    name,
    memberNo,
    tier,
    expiresAt,
    active,
}: {
    name: string;
    memberNo: string | null;
    tier: string;
    expiresAt: string | null;
    active: boolean;
}) {
    return (
        <div className="relative aspect-[1.585] w-full max-w-md overflow-hidden rounded-2xl bg-gradient-to-br from-[#0b1238] via-[#0e1845] to-[#070b22] p-6 text-white shadow-xl">
            {/* dekorasi sudut */}
            <div className="pointer-events-none absolute -top-16 -right-10 size-48 rounded-full bg-white/5" />

            <div className="flex items-start justify-between">
                <span className="font-display text-2xl font-medium tracking-wide">
                    Junso
                </span>
                <div className="text-right">
                    <p className="text-[9px] tracking-[0.2em] text-white/50 uppercase">
                        Status
                    </p>
                    <p
                        className={`text-sm font-semibold tracking-[0.12em] uppercase ${
                            active ? 'text-emerald-300' : 'text-white/60'
                        }`}
                    >
                        {active ? 'Active' : 'Inactive'}
                    </p>
                </div>
            </div>

            <div className="mt-6 flex items-end justify-between gap-4">
                <div className="min-w-0">
                    <p className="text-[9px] tracking-[0.2em] text-white/50 uppercase">
                        Membership Name
                    </p>
                    <p className="truncate text-lg font-semibold tracking-wide uppercase">
                        {name}
                    </p>

                    <p className="mt-3 font-mono text-lg tracking-[0.18em]">
                        {memberNo ? formatMemberNo(memberNo) : '•••• •••• ••••'}
                    </p>

                    <div className="mt-3 flex items-end gap-6">
                        <div>
                            <p className="text-[9px] tracking-[0.2em] text-white/50 uppercase">
                                Type
                            </p>
                            <p className="text-sm font-semibold tracking-[0.12em] uppercase">
                                {tier}
                            </p>
                        </div>
                        <div>
                            <p className="text-[9px] tracking-[0.2em] text-white/50 uppercase">
                                Expiration
                            </p>
                            <p className="text-sm font-semibold tracking-[0.1em] uppercase">
                                {formatExpiration(expiresAt)}
                            </p>
                        </div>
                    </div>
                </div>

                <div className="shrink-0 bg-white p-1.5">
                    <QRCodeSVG
                        value={memberNo ?? 'JUNSO-SKIN-CLUB'}
                        size={72}
                        bgColor="#ffffff"
                        fgColor="#0b1238"
                        level="M"
                    />
                </div>
            </div>
        </div>
    );
}
