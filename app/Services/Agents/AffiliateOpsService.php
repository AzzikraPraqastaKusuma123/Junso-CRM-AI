<?php

namespace App\Services\Agents;

use App\Models\AffiliateContact;
use App\Models\AffiliateContactFollowup;
use App\Models\AffiliateSubmission;
use App\Models\User;
use App\Services\AffiliateFormService;
use App\Services\AiInsightService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Agen Operasional dan Affiliate. Menghitung kontak pertama yang unik dan
 * memisahkan respons, form, serta follow-up. Agen hanya membuat draf pesan,
 * pengiriman tetap dilakukan manusia.
 */
class AffiliateOpsService
{
    public const OUTCOMES = ['proses' => 'Masih proses', 'bergabung' => 'Bergabung', 'menolak' => 'Menolak', 'tidak_aktif' => 'Tidak aktif'];

    public function __construct(
        private readonly AffiliateFormService $forms,
        private readonly AiInsightService $ai,
    ) {}

    /**
     * Kontak yang sudah pernah dihubungi tidak dihitung lagi sebagai kontak pertama.
     *
     * @param  array<string, mixed>  $data
     */
    public function addContact(array $data, User $user): AffiliateContact
    {
        $key = AffiliateContact::keyFor((string) $data['handle']);
        if ($key === '') {
            throw new RuntimeException('Nama akun kreator wajib diisi.');
        }

        $existing = AffiliateContact::query()->with('pic:id,name')->where('handle_key', $key)->first();
        if ($existing) {
            throw new RuntimeException(sprintf(
                '@%s sudah pernah dikontak pertama kali oleh %s pada %s, jadi tidak dihitung lagi. Catat sebagai follow-up saja.',
                $key,
                $existing->pic?->name ?? 'tim',
                $existing->first_contacted_at->timezone('Asia/Jakarta')->format('d-m-Y'),
            ));
        }

        $contact = AffiliateContact::query()->create([
            'handle' => ltrim(trim((string) $data['handle']), '@'),
            'handle_key' => $key,
            'platform' => $data['platform'] ?? 'tiktok',
            'contact_channel' => $data['contact_channel'] ?? 'dm',
            'whatsapp_normalized' => $this->forms->normalizeWhatsapp($data['whatsapp'] ?? null),
            'pic_user_id' => $data['pic_user_id'] ?? $user->id,
            'first_contacted_at' => isset($data['first_contacted_at'])
                ? CarbonImmutable::parse((string) $data['first_contacted_at'], 'Asia/Jakarta')->utc()
                : now(),
            'next_follow_up_on' => $data['next_follow_up_on'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $user->id,
        ]);

        $this->syncForms($contact->id);

        return $contact;
    }

    public function markResponded(AffiliateContact $contact): void
    {
        if ($contact->responded_at === null) {
            $contact->update(['responded_at' => now()]);
        }
    }

    public function logFollowUp(AffiliateContact $contact, User $user, ?string $note, ?string $nextDate): void
    {
        DB::transaction(function () use ($contact, $user, $note, $nextDate): void {
            AffiliateContactFollowup::query()->create([
                'affiliate_contact_id' => $contact->id,
                'user_id' => $user->id,
                'note' => $note !== null ? mb_substr($note, 0, 300) : null,
                'followed_up_at' => now(),
            ]);
            $contact->update(['next_follow_up_on' => $nextDate]);
        });
    }

    /** Hubungkan kontak dengan form affiliate yang masuk lewat nomor WA atau akun TikTok yang sama. */
    public function syncForms(?int $contactId = null): int
    {
        $linked = 0;
        $contacts = AffiliateContact::query()
            ->whereNull('affiliate_submission_id')
            ->when($contactId, fn ($q) => $q->whereKey($contactId))
            ->get();

        foreach ($contacts as $contact) {
            $submission = AffiliateSubmission::query()
                ->where(function ($q) use ($contact): void {
                    $q->whereRaw("LOWER(TRIM(REPLACE(tiktok_username, '@', ''))) = ?", [$contact->handle_key]);
                    if ($contact->whatsapp_normalized) {
                        $q->orWhere('whatsapp_normalized', $contact->whatsapp_normalized);
                    }
                })
                ->orderBy('submitted_at')
                ->first();

            if ($submission) {
                $contact->update([
                    'affiliate_submission_id' => $submission->id,
                    'form_submitted_at' => $submission->submitted_at,
                    'responded_at' => $contact->responded_at ?? $submission->submitted_at,
                ]);
                $linked++;
            }
        }

        return $linked;
    }

    /**
     * @return array<string, mixed>
     */
    public function report(string $from, string $to, ?int $picId = null): array
    {
        $start = CarbonImmutable::parse($from, 'Asia/Jakarta')->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, 'Asia/Jakarta')->addDay()->startOfDay()->utc();
        $between = fn (string $col) => fn ($q) => $q->where($col, '>=', $start)->where($col, '<', $end);
        $base = fn () => AffiliateContact::query()->when($picId, fn ($q) => $q->where('pic_user_id', $picId));

        $firstContacts = $base()->where($between('first_contacted_at'))->count();
        $respondedFromThese = $base()->where($between('first_contacted_at'))->whereNotNull('responded_at')->count();
        $formFromThese = $base()->where($between('first_contacted_at'))->whereNotNull('form_submitted_at')->count();

        $followups = AffiliateContactFollowup::query()
            ->where($between('followed_up_at'))
            ->when($picId, fn ($q) => $q->whereHas('contact', fn ($c) => $c->where('pic_user_id', $picId)));

        $linkedIds = AffiliateContact::query()->whereNotNull('affiliate_submission_id')->pluck('affiliate_submission_id');
        $formsWithoutContact = AffiliateSubmission::query()
            ->where($between('submitted_at'))
            ->whereNotIn('id', $linkedIds)
            ->count();

        $perPic = AffiliateContact::query()
            ->leftJoin('users', 'users.id', '=', 'affiliate_contacts.pic_user_id')
            ->where('first_contacted_at', '>=', $start)->where('first_contacted_at', '<', $end)
            ->groupBy('affiliate_contacts.pic_user_id', 'users.name')
            ->selectRaw('users.name as pic, COUNT(*) as kontak, SUM(CASE WHEN responded_at IS NOT NULL THEN 1 ELSE 0 END) as respons, SUM(CASE WHEN form_submitted_at IS NOT NULL THEN 1 ELSE 0 END) as form')
            ->get()
            ->map(fn ($r): array => ['pic' => $r->pic ?? 'Tanpa PIC', 'kontak' => (int) $r->kontak, 'respons' => (int) $r->respons, 'form' => (int) $r->form])
            ->all();

        return [
            'first_contacts' => $firstContacts,
            'responses' => $base()->where($between('responded_at'))->count(),
            'forms' => $base()->where($between('form_submitted_at'))->count(),
            'followups' => (clone $followups)->count(),
            'followup_contacts' => (clone $followups)->distinct('affiliate_contact_id')->count('affiliate_contact_id'),
            'response_rate' => $firstContacts > 0 ? round($respondedFromThese / $firstContacts * 100, 1) : null,
            'form_rate' => $firstContacts > 0 ? round($formFromThese / $firstContacts * 100, 1) : null,
            'forms_without_contact' => $formsWithoutContact,
            'due_followups' => $base()->where('outcome', 'proses')->whereNotNull('next_follow_up_on')
                ->whereDate('next_follow_up_on', '<=', CarbonImmutable::now('Asia/Jakarta')->toDateString())->count(),
            'per_pic' => $perPic,
        ];
    }

    /**
     * Draf pesan follow-up. Tidak pernah dikirim otomatis.
     *
     * @return array{engine: string, text: string}
     */
    public function draftFollowUp(AffiliateContact $contact): array
    {
        $days = (int) $contact->first_contacted_at->diffInDays(now());
        $stage = $contact->form_submitted_at ? 'sudah isi form' : ($contact->responded_at ? 'sudah membalas, belum isi form' : 'belum membalas');
        $count = $contact->followups()->count();

        $prompt = 'Buat satu draf pesan follow-up singkat dan sopan dalam bahasa Indonesia santai untuk kreator TikTok yang diajak menjadi affiliate Junso, merek skincare pria. '
            ."Data: akun @{$contact->handle}, platform {$contact->platform}, status {$stage}, dihubungi {$days} hari lalu, sudah di-follow-up {$count} kali. "
            .'Maksimal 4 kalimat, tanpa tanda kurung, tanpa janji komisi atau angka yang tidak diberikan. Balas JSON murni dengan kunci pesan.';

        $raw = $this->ai->promptJson($prompt, 'agent.affiliate');
        if (is_string($raw['pesan'] ?? null) && trim($raw['pesan']) !== '') {
            return ['engine' => 'gemini', 'text' => trim($raw['pesan'])];
        }

        $text = match (true) {
            $contact->form_submitted_at !== null => "Halo kak @{$contact->handle}, terima kasih sudah mengisi form affiliate Junso. Tim kami sedang menyiapkan langkah berikutnya, nanti kami kabari jadwal kirim sampel ya kak.",
            $contact->responded_at !== null => "Halo kak @{$contact->handle}, terima kasih sudah membalas. Supaya kami bisa lanjut kirim sampel, boleh minta tolong isi form affiliate Junso dulu ya kak. Kalau ada yang ingin ditanyakan, kabari saja.",
            default => "Halo kak @{$contact->handle}, kami dari Junso, skincare khusus pria. Beberapa hari lalu kami sempat menyapa soal kolaborasi affiliate. Kalau kakak tertarik, kami senang sekali bisa kirim sampel untuk dicoba dulu.",
        };

        return ['engine' => 'template', 'text' => $text];
    }
}
