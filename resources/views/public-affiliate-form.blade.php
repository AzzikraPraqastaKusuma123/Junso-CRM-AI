<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
        <meta name="robots" content="noindex, nofollow, noarchive" />
        <meta name="theme-color" content="#09103A" />
        <title>{{ $form->title }} · JUNSO Official</title>
        <link rel="icon" type="image/svg+xml" href="/icons/junso-app-icon.svg" />
        <link rel="preconnect" href="https://fonts.bunny.net" />
        <link
            href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap"
            rel="stylesheet"
        />
        @vite(['resources/css/app.css'])
    </head>
    <body class="min-h-screen bg-gradient-to-b from-[#09103A]/[0.06] via-[#F5F6FA] to-white font-sans text-[#101828] antialiased selection:bg-[#09103A]/15 selection:text-[#09103A]">
        @php
            $fields = is_array($form->fields) ? $form->fields : [];
            $requireCode = (bool) ($form->require_access_code && trim((string) $form->access_code) !== '');
            $successMsg = session('success');
            $referenceCode = session('reference_code');
            $errorMsg = session('error');
        @endphp

        <main class="mx-auto w-full max-w-2xl px-3 py-6 sm:px-6 sm:py-10">
            <div class="space-y-4">
                {{-- Kartu Identitas Formulir (Mandiri Tanpa Navbar dan Tanpa Tautan Login) --}}
                <section class="overflow-hidden rounded-3xl border border-[#09103A]/10 bg-white shadow-sm">
                    <div class="bg-gradient-to-r from-[#09103A] via-[#14225C] to-[#1E2E73] px-5 py-5 text-white sm:px-7 sm:py-6">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-3">
                                <img
                                    src="/icons/junso-app-icon.svg"
                                    alt="JUNSO Official"
                                    class="h-10 w-10 shrink-0 rounded-xl ring-1 ring-white/25"
                                />
                                <div>
                                    <p class="text-[11px] font-semibold tracking-[0.22em] text-white/75 uppercase">
                                        JUNSO OFFICIAL
                                    </p>
                                    <p class="text-xs text-white/90">
                                        Formulir Resmi Khusus Anggota Affiliate
                                    </p>
                                </div>
                            </div>
                            <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-white/20 bg-white/10 px-2.5 py-1 text-[11px] font-semibold text-white">
                                <svg class="h-3.5 w-3.5 text-emerald-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z" />
                                    <path d="m9 12 2 2 4-4" />
                                </svg>
                                Terverifikasi
                            </span>
                        </div>
                    </div>

                    <div class="px-5 py-5 sm:px-7 sm:py-6">
                        <h1 class="text-xl font-bold tracking-tight text-[#09103A] sm:text-2xl">
                            {{ $form->title }}
                        </h1>
                        @if (filled($form->description))
                            <p class="mt-2.5 text-sm leading-relaxed whitespace-pre-line text-slate-600">{{ $form->description }}</p>
                        @endif
                        <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3.5 text-[11px] text-slate-500">
                            <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 font-medium text-slate-700">
                                <svg class="h-3 w-3 text-[#09103A]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                                </svg>
                                Privasi terjaga · Khusus pendataan affiliate
                            </span>
                            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-1 font-medium text-emerald-800">
                                Pengisian cepat (±1 menit)
                            </span>
                        </div>
                    </div>
                </section>

                @if ($errorMsg)
                    <div class="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-800">
                        {{ $errorMsg }}
                    </div>
                @endif

                @if (! $form->is_active)
                    <section class="rounded-3xl border border-slate-200 bg-white p-7 text-center shadow-sm sm:p-10">
                        <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-50 text-amber-700">
                            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                                <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                            </svg>
                        </div>
                        <h2 class="mt-4 text-lg font-bold text-slate-900">
                            Formulir Sedang Ditutup Sementara
                        </h2>
                        <p class="mx-auto mt-1.5 max-w-md text-sm text-slate-600">
                            Periode pendataan untuk formulir ini sedang ditutup oleh tim JUNSO Official. Silakan hubungi admin affiliate JUNSO di WhatsApp jika membutuhkan bantuan.
                        </p>
                    </section>
                @elseif ($successMsg)
                    <section class="rounded-3xl border border-emerald-200 bg-white p-7 text-center shadow-sm sm:p-10">
                        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-600 ring-1 ring-emerald-200">
                            <svg class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="10" />
                                <path d="m9 12 2 2 4-4" />
                            </svg>
                        </div>
                        <h2 class="mt-4 text-xl font-bold text-[#09103A]">
                            Data Berhasil Terkirim!
                        </h2>
                        <p class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-slate-600">
                            {{ $successMsg }}
                        </p>
                        @if ($referenceCode)
                            <div class="mx-auto mt-5 max-w-xs rounded-2xl border border-slate-200 bg-slate-50 px-5 py-4">
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Nomor Pendaftaran</p>
                                <p class="mt-1 select-all font-mono text-2xl font-bold tracking-widest text-[#09103A]">{{ $referenceCode }}</p>
                                <p class="mt-1.5 text-[11px] leading-relaxed text-slate-500">Simpan / screenshot nomor ini. Sebutkan nomor ini saat menghubungi tim JUNSO agar data Kakak cepat dicek.</p>
                            </div>
                        @endif
                        <div class="mt-6">
                            <a
                                href="{{ url('/f/'.$form->slug) }}"
                                class="inline-flex h-10 items-center justify-center rounded-xl border border-slate-200 bg-slate-50 px-5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                            >
                                Isi Formulir Lagi untuk Akun Lain
                            </a>
                        </div>
                    </section>
                @else
                    <form
                        id="junso-affiliate-form"
                        method="POST"
                        action="{{ url('/f/'.$form->slug) }}"
                        enctype="multipart/form-data"
                        class="space-y-3.5"
                        novalidate
                    >
                        @csrf

                        {{-- Honeypot anti-bot tersembunyi --}}
                        <div aria-hidden="true" class="pointer-events-none fixed -left-[9999px] opacity-0">
                            <label for="website_url">Website</label>
                            <input id="website_url" name="website_url" type="text" tabindex="-1" autocomplete="off" value="" />
                        </div>

                        {{-- Indikator Progres Pengisian --}}
                        <div class="rounded-2xl border border-slate-200/80 bg-white px-4 py-3 shadow-xs">
                            <div class="flex items-center justify-between text-xs">
                                <span class="font-medium text-slate-600">Kelengkapan formulir</span>
                                <span id="form-progress-text" class="font-semibold text-[#09103A] tabular-nums">0%</span>
                            </div>
                            <div class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
                                <div id="form-progress-bar" class="h-full rounded-full bg-[#09103A] transition-all duration-300" style="width: 0%"></div>
                            </div>
                        </div>

                        @if ($requireCode)
                            <div class="rounded-2xl border border-indigo-200 bg-indigo-50/60 p-4 shadow-xs sm:p-5">
                                <label for="access_code" class="flex items-center gap-1.5 text-sm font-semibold text-[#09103A]">
                                    Kode Undangan Khusus Anggota Affiliate
                                    <span class="text-rose-600">*</span>
                                </label>
                                <p class="mt-0.5 text-xs text-slate-600">
                                    Masukkan kode resmi yang dibagikan tim JUNSO di grup anggota affiliate.
                                </p>
                                <input
                                    id="access_code"
                                    name="access_code"
                                    type="text"
                                    required
                                    value="{{ old('access_code') }}"
                                    placeholder="Contoh: JUNSO-AFF-2026"
                                    data-required-field="1"
                                    class="mt-2.5 h-11 w-full rounded-xl border border-indigo-200 bg-white px-3.5 font-mono text-sm text-slate-900 outline-none focus:border-[#09103A] focus:ring-2 focus:ring-[#09103A]/15"
                                />
                                @error('access_code')
                                    <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                        @foreach ($fields as $field)
                            @php
                                $key = (string) ($field['key'] ?? '');
                                $label = (string) ($field['label'] ?? $key);
                                $type = (string) ($field['type'] ?? 'text');
                                $required = (bool) ($field['required'] ?? false);
                                $placeholder = (string) ($field['placeholder'] ?? '');
                                $helper = (string) ($field['helper'] ?? '');
                                $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                                $oldVal = old("answers.{$key}");
                                $errKey = "answers.{$key}";
                                if ($type === 'image') {
                                    $errKey = $errors->has("files.{$key}") ? "files.{$key}" : collect($errors->keys())->first(fn ($k) => str_starts_with($k, "files.{$key}."), "files.{$key}");
                                }
                            @endphp
                            @if ($key !== '')
                                <div class="rounded-2xl border {{ $errors->has($errKey) ? 'border-rose-300 ring-1 ring-rose-200' : 'border-slate-200/90' }} bg-white p-4 shadow-xs transition-colors sm:p-5">
                                    <label for="field_{{ $key }}" class="block text-sm font-semibold text-slate-900">
                                        {{ $label }}
                                        @if ($required)
                                            <span class="ml-1 text-rose-600">*</span>
                                        @endif
                                    </label>
                                    @if ($helper !== '' && $type !== 'checkbox' && $type !== 'image')
                                        <p class="mt-1 text-xs text-slate-500">{{ $helper }}</p>
                                    @endif

                                    <div class="mt-2.5">
                                        @if ($type === 'textarea')
                                            <textarea
                                                id="field_{{ $key }}"
                                                name="answers[{{ $key }}]"
                                                rows="3"
                                                placeholder="{{ $placeholder }}"
                                                @if ($required) required data-required-field="1" @endif
                                                class="w-full rounded-xl border border-slate-300 bg-slate-50/40 px-3.5 py-2.5 text-sm text-slate-900 outline-none focus:border-[#09103A] focus:bg-white focus:ring-2 focus:ring-[#09103A]/15"
                                            >{{ is_string($oldVal) ? $oldVal : '' }}</textarea>
                                        @elseif ($type === 'select')
                                            <select
                                                id="field_{{ $key }}"
                                                name="answers[{{ $key }}]"
                                                @if ($required) required data-required-field="1" @endif
                                                class="h-11 w-full rounded-xl border border-slate-300 bg-slate-50/40 px-3.5 text-sm text-slate-900 outline-none focus:border-[#09103A] focus:bg-white focus:ring-2 focus:ring-[#09103A]/15"
                                            >
                                                <option value="">-- Pilih salah satu --</option>
                                                @foreach ($options as $opt)
                                                    <option value="{{ $opt }}" @selected((string) $oldVal === (string) $opt)>{{ $opt }}</option>
                                                @endforeach
                                            </select>
                                        @elseif ($type === 'image')
                                            @if ($helper !== '')
                                                <p class="-mt-1 mb-2.5 text-xs text-slate-500">{{ $helper }}</p>
                                            @endif
                                            <label
                                                for="field_{{ $key }}"
                                                data-image-drop="{{ $key }}"
                                                class="flex cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/60 px-4 py-5 text-center transition-colors hover:border-[#09103A] hover:bg-white"
                                            >
                                                <svg class="h-7 w-7 text-[#09103A]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <rect x="3" y="3" width="18" height="18" rx="3" />
                                                    <circle cx="9" cy="9" r="2" />
                                                    <path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21" />
                                                </svg>
                                                <span class="text-sm font-semibold text-[#09103A]" data-image-label="{{ $key }}">Pilih gambar dari galeri</span>
                                                <span class="text-xs text-slate-500">JPG, PNG, WEBP, atau HEIC. Maksimal 3 gambar, 10 MB per gambar.</span>
                                            </label>
                                            <input
                                                id="field_{{ $key }}"
                                                name="files[{{ $key }}][]"
                                                type="file"
                                                accept="image/*,.heic,.heif"
                                                multiple
                                                data-image-input="{{ $key }}"
                                                data-max="3"
                                                @if ($required) required data-required-field="1" @endif
                                                class="sr-only"
                                            />
                                            <div class="mt-2.5 grid grid-cols-3 gap-2 empty:hidden" data-image-preview="{{ $key }}"></div>
                                            <p class="mt-1.5 hidden text-xs font-medium text-amber-700" data-image-note="{{ $key }}"></p>
                                            @if ($errors->any())
                                                <p class="mt-1.5 text-xs text-amber-700">Gambar perlu dipilih ulang karena ada isian lain yang perlu diperbaiki.</p>
                                            @endif
                                        @elseif ($type === 'checkbox')
                                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 hover:bg-slate-50">
                                                <input
                                                    id="field_{{ $key }}"
                                                    name="answers[{{ $key }}]"
                                                    type="checkbox"
                                                    value="1"
                                                    @checked(filter_var($oldVal, FILTER_VALIDATE_BOOL))
                                                    @if ($required) required data-required-field="1" @endif
                                                    class="mt-0.5 h-4 w-4 shrink-0 rounded border-slate-300 text-[#09103A] focus:ring-[#09103A]"
                                                />
                                                <span class="text-sm leading-snug text-slate-700">
                                                    {{ $helper !== '' ? $helper : 'Saya menyetujui pernyataan di atas' }}
                                                </span>
                                            </label>
                                        @else
                                            <input
                                                id="field_{{ $key }}"
                                                name="answers[{{ $key }}]"
                                                type="{{ $type === 'number' ? 'number' : ($type === 'phone' ? 'tel' : 'text') }}"
                                                @if ($type === 'number') min="12" max="100" inputmode="numeric" @endif
                                                @if ($type === 'phone') inputmode="tel" @endif
                                                value="{{ is_scalar($oldVal) ? $oldVal : '' }}"
                                                placeholder="{{ $placeholder }}"
                                                @if ($required) required data-required-field="1" @endif
                                                class="h-11 w-full rounded-xl border border-slate-300 bg-slate-50/40 px-3.5 text-sm text-slate-900 outline-none focus:border-[#09103A] focus:bg-white focus:ring-2 focus:ring-[#09103A]/15"
                                            />
                                        @endif
                                    </div>

                                    @error($errKey)
                                        <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif
                        @endforeach

                        <div class="pt-1">
                            <button
                                id="form-submit-btn"
                                type="submit"
                                class="inline-flex h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-2xl bg-[#09103A] px-6 text-sm font-semibold text-white shadow-md transition-all hover:bg-[#14225C] active:scale-[0.99] disabled:opacity-60"
                            >
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z" />
                                    <path d="m21.854 2.147-10.94 10.939" />
                                </svg>
                                <span id="form-submit-label">Kirim Data Affiliate JUNSO</span>
                            </button>
                        </div>
                    </form>
                @endif

                <footer class="pt-2 pb-6 text-center text-[11px] text-slate-400">
                    © {{ date('Y') }} JUNSO Official · Formulir Eksklusif Anggota Affiliate
                </footer>
            </div>
        </main>

        <script nonce="{{ $cspNonce ?? '' }}">
            (function () {
                var form = document.getElementById('junso-affiliate-form');
                if (!form) return;
                var reqEls = Array.prototype.slice.call(form.querySelectorAll('[data-required-field="1"]'));
                var bar = document.getElementById('form-progress-bar');
                var txt = document.getElementById('form-progress-text');
                var btn = document.getElementById('form-submit-btn');
                var lbl = document.getElementById('form-submit-label');

                function updateProgress() {
                    if (!reqEls.length) {
                        if (bar) bar.style.width = '100%';
                        if (txt) txt.textContent = '100%';
                        return;
                    }
                    var done = 0;
                    for (var i = 0; i < reqEls.length; i++) {
                        var el = reqEls[i];
                        if (el.type === 'checkbox') {
                            if (el.checked) done++;
                        } else if (String(el.value || '').trim() !== '') {
                            done++;
                        }
                    }
                    var pct = Math.round((done / reqEls.length) * 100);
                    if (bar) bar.style.width = pct + '%';
                    if (txt) txt.textContent = pct + '%';
                }

                form.addEventListener('input', updateProgress);
                form.addEventListener('change', updateProgress);
                // Pertanyaan Gambar: pratinjau, hapus per gambar, tarik dan lepas, batas jumlah dan ukuran.
                var MAX_MB = 10;
                Array.prototype.slice.call(form.querySelectorAll('[data-image-input]')).forEach(function (input) {
                    var key = input.getAttribute('data-image-input');
                    var max = parseInt(input.getAttribute('data-max') || '3', 10);
                    var preview = form.querySelector('[data-image-preview="' + key + '"]');
                    var note = form.querySelector('[data-image-note="' + key + '"]');
                    var drop = form.querySelector('[data-image-drop="' + key + '"]');
                    var label = form.querySelector('[data-image-label="' + key + '"]');
                    var chosen = [];
                    var canSet = true;
                    try { new DataTransfer(); } catch (e) { canSet = false; }

                    function isImage(f) {
                        return /^image\//.test(f.type) || /\.(heic|heif)$/i.test(f.name);
                    }
                    function showNote(msg) {
                        if (!note) return;
                        note.textContent = msg || '';
                        note.classList.toggle('hidden', !msg);
                    }
                    function sync() {
                        if (canSet) {
                            var dt = new DataTransfer();
                            chosen.forEach(function (f) { dt.items.add(f); });
                            input.files = dt.files;
                        }
                        if (label) label.textContent = chosen.length ? (chosen.length + ' gambar dipilih, ketuk untuk tambah') : 'Pilih gambar dari galeri';
                        if (preview) {
                            preview.innerHTML = '';
                            chosen.forEach(function (f, i) {
                                var box = document.createElement('div');
                                box.className = 'relative aspect-[3/4] overflow-hidden rounded-lg border border-slate-200 bg-slate-100';
                                var img = document.createElement('img');
                                img.alt = f.name;
                                img.className = 'h-full w-full object-cover';
                                img.src = URL.createObjectURL(f);
                                img.onload = function () { URL.revokeObjectURL(img.src); };
                                box.appendChild(img);
                                if (canSet) {
                                    var rm = document.createElement('button');
                                    rm.type = 'button';
                                    rm.setAttribute('aria-label', 'Hapus ' + f.name);
                                    rm.className = 'absolute right-1 top-1 flex h-6 w-6 items-center justify-center rounded-full bg-slate-900/70 text-sm font-bold text-white';
                                    rm.textContent = '×';
                                    rm.addEventListener('click', function () {
                                        chosen.splice(i, 1);
                                        showNote('');
                                        sync();
                                        updateProgress();
                                    });
                                    box.appendChild(rm);
                                }
                                preview.appendChild(box);
                            });
                        }
                    }
                    function add(list) {
                        var problems = [];
                        Array.prototype.slice.call(list || []).forEach(function (f) {
                            if (!isImage(f)) { problems.push(f.name + ' bukan gambar.'); return; }
                            if (f.size > MAX_MB * 1024 * 1024) { problems.push(f.name + ' lebih dari ' + MAX_MB + ' MB.'); return; }
                            if (chosen.length >= max) { problems.push('Maksimal ' + max + ' gambar.'); return; }
                            chosen.push(f);
                        });
                        showNote(problems.filter(function (p, i, a) { return a.indexOf(p) === i; }).join(' '));
                        sync();
                        updateProgress();
                    }

                    input.addEventListener('change', function () {
                        if (!canSet) {
                            chosen = Array.prototype.slice.call(input.files || []).slice(0, max);
                            sync();
                            return;
                        }
                        var picked = input.files;
                        add(picked);
                    });
                    if (drop && canSet) {
                        drop.addEventListener('dragover', function (e) { e.preventDefault(); drop.classList.add('border-[#09103A]', 'bg-white'); });
                        drop.addEventListener('dragleave', function () { drop.classList.remove('border-[#09103A]', 'bg-white'); });
                        drop.addEventListener('drop', function (e) {
                            e.preventDefault();
                            drop.classList.remove('border-[#09103A]', 'bg-white');
                            add(e.dataTransfer && e.dataTransfer.files);
                        });
                    }
                });

                form.addEventListener('submit', function () {
                    if (btn) btn.disabled = true;
                    var hasImages = Array.prototype.slice.call(form.querySelectorAll('[data-image-input]')).some(function (el) { return el.files && el.files.length > 0; });
                    if (lbl) lbl.textContent = hasImages ? 'Mengunggah gambar dan data...' : 'Mengirim Data...';
                });
                updateProgress();
            })();
        </script>
    </body>
</html>
