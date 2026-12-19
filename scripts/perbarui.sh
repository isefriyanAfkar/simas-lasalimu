#!/usr/bin/env bash
#
# Memperbarui SIMAS di server: down, backup database, git pull, composer
# install, migrate, seeder peran dan izin, seeder aturan poin, seeder kode
# surat, cache ulang, up.
#
# Pemakaian (dari folder aplikasi, yang berisi file artisan):
#   PHP_BIN=<jalur php> COMPOSER_PHAR=<jalur composer> bash scripts/perbarui.sh
#   PHP_BIN=<jalur php> COMPOSER_PHAR=<jalur composer> bash scripts/perbarui.sh --dry-run
#
# - PHP_BIN kosong       -> memakai "php".
# - COMPOSER_PHAR kosong -> memakai perintah "composer".
# - COMPOSER_PHAR diisi  -> Composer dijalankan sebagai "$PHP_BIN $COMPOSER_PHAR".
# - BACKUP_DIR kosong    -> backup disimpan di "$HOME/backup-simas". Folder
#                           ini harus di luar folder aplikasi dan di luar
#                           public_html.
# - DUMP_BIN kosong      -> memakai "mariadb-dump" kalau ada, selain itu
#                           "mysqldump".
# - --dry-run            -> hanya mencetak perintah, tidak menjalankan apa pun.
#
# Backup: sesudah mode pemeliharaan dan sebelum git pull, database dari .env
# (DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD) di-dump ke
# BACKUP_DIR/simas-<tanggal>-<jam>-UTC.sql.gz. Tanggal dan jamnya selalu UTC
# (bertanda -UTC), karena zona waktu sekolah disimpan di database (Pengaturan
# Sekolah) dan tidak dibaca skrip ini. Kredensial ditulis ke file opsi
# sementara (mode 600) yang dibaca dump lewat --defaults-extra-file, jadi
# tidak pernah dicetak, tidak muncul di daftar proses, dan tidak masuk
# riwayat perintah; file itu dihapus saat skrip selesai. Dump dianggap gagal
# kalau perintahnya gagal, hasilnya kosong, atau tidak diakhiri penanda
# "Dump completed". Sesudah backup berhasil, backup buatan skrip ini
# (simas-*.sql.gz) yang lebih dari 14 hari dihapus, hanya di BACKUP_DIR.
#
# Jalan ulang: git pull bisa mengubah skrip ini sendiri, sedangkan proses bash
# yang sedang berjalan tetap memakai isi lamanya. Karena itu isi
# scripts/perbarui.sh (cksum) dicatat di awal; sesudah "Ambil kode terbaru",
# kalau isinya berubah, skrip versi baru dijalankan ulang dengan exec, dengan
# argumen yang sama, SIMAS_PERBARUI_LANJUT=1, dan letak backup (lewat
# SIMAS_PERBARUI_BACKUP) supaya pesan gagal tetap menyebutnya. PHP_BIN,
# COMPOSER_PHAR, BACKUP_DIR, dan DUMP_BIN ikut terbawa. Dalam mode lanjutan
# skrip tidak lagi masuk mode pemeliharaan, tidak backup, tidak git pull, dan
# tidak pernah exec lagi; ia langsung mulai dari "Pasang dependensi". Pada
# --dry-run tidak ada pull dan tidak ada exec; skrip hanya mencetak bahwa ia
# akan dijalankan ulang bila isinya berubah.
#
# Kalau satu langkah gagal, skrip berhenti dan situs dibiarkan dalam mode
# pemeliharaan, supaya pengunjung tidak melihat aplikasi yang setengah
# diperbarui. Skrip mencetak langkah yang gagal, letak file backup, dan
# perintah untuk menyalakan situs lagi.

set -uo pipefail

PHP_BIN="${PHP_BIN:-}"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_PHAR="${COMPOSER_PHAR:-}"
BACKUP_DIR="${BACKUP_DIR:-}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backup-simas}"
DUMP_BIN="${DUMP_BIN:-}"
BACKUP_HARI=14
BACKUP_FILE=""
OPSI_DB=""
DRY_RUN=0
SKRIP="scripts/perbarui.sh"
ARGUMEN=("$@")
LANJUT="${SIMAS_PERBARUI_LANJUT:-}"

# Sidik isi skrip (cksum ada di Linux biasa dan Git Bash), dicatat sebelum
# apa pun dijalankan.
sidik_skrip() {
    if [ -f "$SKRIP" ]; then
        cksum < "$SKRIP"
    fi
}

SIDIK_AWAL="$(sidik_skrip)"

if [ "$LANJUT" = "1" ]; then
    BACKUP_FILE="${SIMAS_PERBARUI_BACKUP:-}"
fi

for argument in "$@"; do
    case "$argument" in
        --dry-run)
            DRY_RUN=1
            ;;
        *)
            echo "Pilihan tidak dikenal: $argument" >&2
            echo "Pemakaian: PHP_BIN=<jalur php> COMPOSER_PHAR=<jalur composer> bash scripts/perbarui.sh [--dry-run]" >&2
            exit 2
            ;;
    esac
done

if [ ! -f artisan ]; then
    echo "Berhenti: file artisan tidak ada di folder ini ($(pwd))." >&2
    echo "Jalankan skrip ini dari folder aplikasi SIMAS, misalnya: cd ~/domains/<alamat>/app" >&2
    exit 1
fi

if [ -n "$COMPOSER_PHAR" ]; then
    COMPOSER=("$PHP_BIN" "$COMPOSER_PHAR")
else
    COMPOSER=(composer)
fi

MAINTENANCE_ON=0

fail() {
    local step="$1"

    echo >&2
    echo "GAGAL pada langkah: $step" >&2

    if [ -n "$BACKUP_FILE" ]; then
        echo "Backup database ada di: $BACKUP_FILE" >&2
    else
        echo "Backup database belum dibuat pada pembaruan ini." >&2
    fi

    if [ "$MAINTENANCE_ON" -eq 1 ]; then
        echo "Situs masih dalam mode pemeliharaan." >&2
        echo "Perbaiki penyebabnya, ulangi langkah yang gagal dan langkah sesudahnya," >&2
        echo "lalu nyalakan situs lagi dengan:" >&2
        echo "    $PHP_BIN artisan up" >&2
    else
        echo "Situs belum masuk mode pemeliharaan dan tetap berjalan seperti sebelumnya." >&2
    fi

    exit 1
}

run() {
    local step="$1"
    shift

    echo "==> $step"
    echo "    $*"

    if [ "$DRY_RUN" -eq 1 ]; then
        return 0
    fi

    "$@" || fail "$step"
}

hapus_opsi_db() {
    if [ -n "$OPSI_DB" ] && [ -f "$OPSI_DB" ]; then
        rm -f "$OPSI_DB"
    fi
}

trap hapus_opsi_db EXIT

# Nilai satu kunci dari .env (baris terakhir yang cocok), tanpa menjalankan
# isi .env. Tanda kutip tunggal atau ganda di sekeliling nilai dibuang.
baca_env() {
    local kunci="$1"
    local nilai

    nilai="$(grep -E "^[[:space:]]*${kunci}[[:space:]]*=" .env | tail -n 1 | sed -E "s/^[[:space:]]*${kunci}[[:space:]]*=[[:space:]]*//; s/[[:space:]]+$//")"

    case "$nilai" in
        \"*\") nilai="${nilai:1:${#nilai}-2}" ;;
        \'*\') nilai="${nilai:1:${#nilai}-2}" ;;
    esac

    printf '%s' "$nilai"
}

# Jalur absolut folder backup; gagal kalau folder itu ada di dalam folder
# aplikasi atau di dalam public_html.
periksa_folder_backup() {
    local aplikasi

    aplikasi="$(pwd -P)"
    mkdir -p "$BACKUP_DIR" || return 1
    chmod 700 "$BACKUP_DIR" || return 1
    BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd -P)" || return 1

    case "$BACKUP_DIR/" in
        "$aplikasi"/*)
            echo "Folder backup $BACKUP_DIR ada di dalam folder aplikasi." >&2
            return 1
            ;;
        */public_html/*)
            echo "Folder backup $BACKUP_DIR ada di dalam public_html." >&2
            return 1
            ;;
    esac
}

backup_database() {
    local dump nama_db mentah

    if [ ! -f .env ]; then
        echo "File .env tidak ada di folder aplikasi." >&2
        return 1
    fi

    periksa_folder_backup || return 1

    if [ -n "$DUMP_BIN" ]; then
        dump="$DUMP_BIN"
    elif command -v mariadb-dump > /dev/null 2>&1; then
        dump=mariadb-dump
    else
        dump=mysqldump
    fi

    nama_db="$(baca_env DB_DATABASE)"

    if [ -z "$nama_db" ]; then
        echo "DB_DATABASE kosong di .env." >&2
        return 1
    fi

    OPSI_DB="$(umask 077 && mktemp)" || return 1
    {
        echo "[client]"
        [ -n "$(baca_env DB_HOST)" ] && echo "host=$(baca_env DB_HOST)"
        [ -n "$(baca_env DB_PORT)" ] && echo "port=$(baca_env DB_PORT)"
        echo "user=$(baca_env DB_USERNAME)"
        echo "password=\"$(baca_env DB_PASSWORD | sed 's/\\/\\\\/g; s/"/\\"/g')\""
    } > "$OPSI_DB" || return 1

    BACKUP_FILE="$BACKUP_DIR/simas-$(date -u +%Y%m%d-%H%M%S)-UTC.sql.gz"
    mentah="${BACKUP_FILE%.gz}"

    (umask 077 && "$dump" --defaults-extra-file="$OPSI_DB" --single-transaction --quick --routines --triggers --no-tablespaces "$nama_db" > "$mentah")
    local status=$?
    hapus_opsi_db

    if [ "$status" -ne 0 ]; then
        echo "Perintah $dump gagal (kode $status)." >&2
        rm -f "$mentah"
        BACKUP_FILE=""
        return 1
    fi

    if [ ! -s "$mentah" ]; then
        echo "Hasil dump kosong (0 byte)." >&2
        rm -f "$mentah"
        BACKUP_FILE=""
        return 1
    fi

    if ! tail -n 1 "$mentah" | grep -q "Dump completed"; then
        echo "Hasil dump tidak lengkap (tidak diakhiri \"Dump completed\")." >&2
        rm -f "$mentah"
        BACKUP_FILE=""
        return 1
    fi

    if ! gzip "$mentah" || [ ! -s "$BACKUP_FILE" ]; then
        echo "Gagal memadatkan hasil dump." >&2
        BACKUP_FILE="$mentah"
        return 1
    fi

    echo "    Backup: $BACKUP_FILE ($(du -h "$BACKUP_FILE" | cut -f1))"
    find "$BACKUP_DIR" -maxdepth 1 -type f -name 'simas-*.sql.gz' -mtime +"$BACKUP_HARI" -print -delete | sed 's/^/    Backup lama dihapus: /'
}

# Pemeriksaan prasyarat: gagal di sini tidak menyentuh situs.
periksa_prasyarat() {
    # Validasi DUMP_BIN kalau diatur: harus file biasa yang bisa dijalankan.
    if [ -n "$DUMP_BIN" ] && { [ ! -f "$DUMP_BIN" ] || [ ! -x "$DUMP_BIN" ]; }; then
        echo "DUMP_BIN=$DUMP_BIN tidak ditemukan atau tidak bisa dijalankan." >&2
        return 1
    fi

    # Validasi BACKUP_DIR (buat folder jika belum ada, cek bukan di dalam app/public_html)
    periksa_folder_backup || return 1
}

periksa_prasyarat || { echo "Berhenti sebelum mode pemeliharaan: situs tetap menyala." >&2; exit 1; }

if [ "$DRY_RUN" -eq 1 ]; then
    echo "(dry-run: perintah hanya dicetak, tidak dijalankan)"
fi

# Sesudah git pull: kalau isi scripts/perbarui.sh berubah, proses bash ini
# masih memakai isi lama, jadi skrip versi baru dijalankan ulang lewat exec
# (satu kali; mode lanjutan tidak pernah exec lagi).
jalan_ulang_bila_berubah() {
    local sidik_baru

    if [ "$DRY_RUN" -eq 1 ]; then
        echo "    Kalau git pull mengubah $SKRIP, skrip akan dijalankan ulang dengan versi barunya."
        return 0
    fi

    sidik_baru="$(sidik_skrip)"

    if [ -n "$SIDIK_AWAL" ] && [ "$sidik_baru" != "$SIDIK_AWAL" ]; then
        echo "==> $SKRIP berubah oleh git pull: menjalankan ulang dengan versi baru"
        echo "    (mode pemeliharaan, backup, dan git pull tidak diulang)"

        exec env \
            SIMAS_PERBARUI_LANJUT=1 \
            SIMAS_PERBARUI_BACKUP="$BACKUP_FILE" \
            PHP_BIN="$PHP_BIN" \
            COMPOSER_PHAR="$COMPOSER_PHAR" \
            BACKUP_DIR="$BACKUP_DIR" \
            DUMP_BIN="$DUMP_BIN" \
            bash "$SKRIP" ${ARGUMEN[@]+"${ARGUMEN[@]}"}
    fi
}

if [ "$LANJUT" = "1" ]; then
    echo "==> Melanjutkan dengan $SKRIP versi baru (mode pemeliharaan, backup, dan git pull sudah dikerjakan)"
    MAINTENANCE_ON=1
else
    run "Mode pemeliharaan" "$PHP_BIN" artisan down
    MAINTENANCE_ON=1

    echo "==> Backup database"
    echo "    dump database dari .env ke $BACKUP_DIR/simas-<tanggal>-<jam>-UTC.sql.gz (kredensial tidak dicetak)"
    echo "    hapus simas-*.sql.gz lebih dari $BACKUP_HARI hari di folder itu"

    if [ "$DRY_RUN" -eq 0 ]; then
        backup_database || fail "Backup database"
    fi

    run "Ambil kode terbaru" git pull --ff-only
    jalan_ulang_bila_berubah
fi

run "Pasang dependensi" "${COMPOSER[@]}" install --no-dev --optimize-autoloader --no-interaction
run "Migrasi database" "$PHP_BIN" artisan migrate --force
run "Seeder peran dan izin" "$PHP_BIN" artisan db:seed --class=PeranDanIzinSeeder --force
run "Seeder aturan poin" "$PHP_BIN" artisan db:seed --class=AturanPoinSeeder --force
run "Seeder kode surat" "$PHP_BIN" artisan db:seed --class=KodeSuratSeeder --force
run "Buang cache lama" "$PHP_BIN" artisan optimize:clear
run "Buat cache baru" "$PHP_BIN" artisan optimize
run "Nyalakan situs" "$PHP_BIN" artisan up
MAINTENANCE_ON=0

if [ "$DRY_RUN" -eq 1 ]; then
    echo "Selesai (dry-run)."
else
    echo "Selesai: SIMAS sudah diperbarui dan situs menyala lagi."
fi
