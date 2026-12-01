#!/usr/bin/env bash
# ════════════════════════════════════════════════════════════════════════
# Update Junso dalam SATU perintah: deploy ke server (FTP) + push ke GitHub.
#
# Pemakaian:
#   ./update.sh "pesan commit"                    # kode/tampilan berubah
#   ./update.sh "pesan commit" --migrate          # + ada migration baru
#   ./update.sh "pesan commit" --vendor           # + tambah/update composer
#   ./update.sh "pesan commit" --vendor --migrate # gabungan
#
# Yang dilakukan:
#   1. ./deploy.sh  -> build frontend + upload ke shop.junso.id (lihat DEPLOY.md)
#   2. git add -A + commit + push ke origin/main
# ════════════════════════════════════════════════════════════════════════
set -uo pipefail
cd "$(dirname "$0")"

MSG="${1:-}"
if [ -z "$MSG" ]; then
  echo "✗ Pesan commit wajib diisi."
  echo "  Contoh: ./update.sh \"perbaiki tampilan ongkir\""
  echo "          ./update.sh \"tambah tabel diskon\" --migrate"
  exit 1
fi
shift || true
DEPLOY_FLAGS=("$@") # --migrate / --vendor diteruskan apa adanya ke deploy.sh

echo "════════════════════════════════════════════════"
echo "▶ LANGKAH 1/2 — Deploy ke server (shop.junso.id)"
echo "════════════════════════════════════════════════"
# Ekspansi aman untuk array kosong di bawah `set -u` (bash 3.2 macOS):
# tanpa flag, DEPLOY_FLAGS kosong dan "${arr[@]}" memicu "unbound variable".
./deploy.sh ${DEPLOY_FLAGS[@]+"${DEPLOY_FLAGS[@]}"}
rc=$?

# deploy.sh kini memverifikasi migrasi sendiri (marker "MIGRASI SELESAI") dan
# keluar non-zero bila gagal. Hanya exit 0 yang dianggap sukses — selain itu
# batalkan supaya GitHub tidak ikut terupdate atas deploy yang gagal.
if [ "$rc" -ne 0 ]; then
  echo ""
  echo "✗ Deploy gagal (exit $rc). GitHub TIDAK diupdate. Perbaiki dulu lalu ulangi."
  exit "$rc"
fi

echo ""
echo "════════════════════════════════════════════════"
echo "▶ LANGKAH 2/2 — Update GitHub (origin/main)"
echo "════════════════════════════════════════════════"

# Jaga-jaga: jangan pernah commit berkas rahasia.
git add -A
if git diff --cached --name-only | grep -qiE '(^|/)\.env$|\.deploy\.env|deploycred'; then
  echo "✗ Terdeteksi berkas rahasia ter-stage (.env/.deploy.env/deploycred). Batal."
  git reset -q
  exit 1
fi

if git diff --cached --quiet; then
  echo "  (tidak ada perubahan untuk di-commit — server sudah diupdate, GitHub dilewati)"
else
  git commit -m "$MSG"
  if git push origin main; then
    echo "  ✓ ter-push ke GitHub (origin/main)"
  else
    echo "  ✗ git push gagal. Commit sudah dibuat lokal — jalankan 'git push' manual."
    exit 1
  fi
fi

echo ""
echo "✔ Update selesai. Server: https://shop.junso.id"
