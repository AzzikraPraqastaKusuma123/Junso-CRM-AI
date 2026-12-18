export type PasswordCheck = {
    ok: boolean;
    score: 0 | 1 | 2 | 3 | 4;
    label: string;
    hints: string[];
};

export function evaluatePasswordStrength(
    password: string,
    isAdmin: boolean,
): PasswordCheck {
    const min = isAdmin ? 12 : 8;
    const hasLower = /[a-z]/.test(password);
    const hasUpper = /[A-Z]/.test(password);
    const hasDigit = /[0-9]/.test(password);
    const hasSymbol = /[^A-Za-z0-9]/.test(password);
    const longEnough = password.length >= min;

    const hints: string[] = [];
    if (!longEnough) hints.push(`Minimal ${min} karakter`);
    if (isAdmin && !hasUpper) hints.push("Huruf besar");
    if (isAdmin && !hasLower) hints.push("Huruf kecil");
    if (!hasLower && !hasUpper) hints.push("Huruf");
    if (!hasDigit) hints.push("Angka");
    if (isAdmin && !hasSymbol) hints.push("Simbol (!@#$...)");

    let pts = 0;
    if (longEnough) pts++;
    if (hasLower && hasUpper) pts++;
    if (hasDigit) pts++;
    if (hasSymbol || password.length >= 14) pts++;

    const score = Math.min(4, pts) as 0 | 1 | 2 | 3 | 4;
    const ok = isAdmin
        ? longEnough && hasLower && hasUpper && hasDigit && hasSymbol
        : longEnough && (hasLower || hasUpper) && hasDigit;

    const label =
        password.length === 0
            ? "Belum diisi"
            : score <= 1
              ? "Lemah"
              : score === 2
                ? "Sedang"
                : score === 3
                  ? "Bagus"
                  : "Sangat Kuat";

    return { ok, score, label, hints };
}

export function generateStrongPassword(length = 16): string {
    const upper = "ABCDEFGHJKLMNPQRSTUVWXYZ";
    const lower = "abcdefghijkmnopqrstuvwxyz";
    const digits = "23456789";
    const symbols = "!@#$%&*-_+=";
    const all = upper + lower + digits + symbols;

    const picks = [
        upper[randomIndex(upper.length)],
        lower[randomIndex(lower.length)],
        digits[randomIndex(digits.length)],
        symbols[randomIndex(symbols.length)],
    ];

    while (picks.length < length) {
        picks.push(all[randomIndex(all.length)]);
    }

    for (let i = picks.length - 1; i > 0; i--) {
        const j = randomIndex(i + 1);
        [picks[i], picks[j]] = [picks[j], picks[i]];
    }

    return picks.join("");
}

function randomIndex(max: number): number {
    if (typeof window !== "undefined" && window.crypto?.getRandomValues) {
        const arr = new Uint32Array(1);
        window.crypto.getRandomValues(arr);
        return arr[0] % max;
    }
    return Math.floor(Math.random() * max);
}
