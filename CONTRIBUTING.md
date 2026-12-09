# Panduan Kontribusi

Terima kasih sudah mau ikut membangun **Kartu Anggota NFC**! Kontribusi apa pun dihargai: laporan bug, ide fitur, perbaikan dokumentasi, terjemahan, maupun kode.

## Sebelum mulai

- Cek [Issues](https://github.com/ranupaners-arch/kartu-anggota-nfc/issues) dulu supaya tidak dobel. Untuk fitur besar, buka issue dan diskusikan sebelum menulis kode.
- **Celah keamanan jangan dibuka di issue publik.** Ikuti [SECURITY.md](SECURITY.md).
- Baca [docs/PRD.md](docs/PRD.md) untuk memahami tujuan produk.

## Menyiapkan lingkungan

Ikuti bagian [Menjalankan untuk pengembangan](README.md#menjalankan-untuk-pengembangan) di README (PHP 8.3+, Composer, Node.js, PostgreSQL, Valkey/Redis; Flutter untuk app).

Jangan pernah commit `.env`, keystore, kunci kartu (`CARD_KEY_*`), atau data anggota asli. Pakai data contoh dari seeder.

## Alur kerja

1. **Siapkan salinan kerja.** Kontributor luar membuat fork. Maintainer atau kolaborator dengan akses tulis boleh membuat branch langsung di repo ini. Jangan pernah commit langsung ke `main`.
2. **Sinkronkan `main`, lalu buat branch dari situ** (lihat [Penamaan branch](#penamaan-branch)):
   ```bash
   git switch main && git pull --ff-only        # fork: git fetch upstream && git merge --ff-only upstream/main
   git switch -c feat/ringkasan-singkat
   ```
3. Buat perubahan kecil dan fokus: satu branch dan satu PR untuk satu tujuan.
4. Jalankan tes sebelum push:
   ```bash
   cd backend && php artisan test     # backend + dashboard
   cd app && flutter test             # app Android
   ```
5. Buka pull request ke `main` dan isi deskripsinya: apa yang berubah, kenapa, cara mengujinya, dan screenshot untuk perubahan tampilan. Judul PR mengikuti [format commit](#format-commit). Kaitkan issue dengan `Closes #123` di deskripsi.
6. Maintainer meninjau PR. CI harus hijau sebelum merge. Untuk kontributor luar, workflow baru berjalan setelah disetujui maintainer.
7. Setelah merge, hapus branch-nya.

### Penamaan branch

Format: `<tipe>/<ringkasan-singkat>`, atau `<tipe>/<nomor-issue>-<ringkasan-singkat>` bila ada issue.

- `tipe` sama dengan tipe commit: `feat`, `fix`, `docs`, `style`, `refactor`, `perf`, `test`, `build`, `ci`, `chore`.
- Huruf kecil, kata dipisah tanda hubung, hanya ASCII, tanpa spasi. Singkat dan menjelaskan tujuan.
- Contoh: `feat/webhook-keluar`, `fix/123-antre-ulang-scan`, `docs/perjelas-alur-branch`.
- Branch bot (`dependabot/…`) dibuat otomatis dan tidak perlu diubah.
- **Satu branch untuk satu fitur atau satu perbaikan**, bukan satu branch per commit. Selama mengerjakannya, buat banyak commit kecil di branch yang sama (termasuk perbaikan setelah CI atau review), lalu gabungkan lewat satu PR.
- Branch berumur pendek: setelah PR di-merge, hapus branch-nya. Fitur yang terlalu besar dipecah menjadi beberapa fitur, masing-masing dengan branch dan PR sendiri.

### Menjaga branch tetap mutakhir

- Bila `main` berubah dan branch-mu perlu perubahan itu atau terjadi konflik, gabungkan `main` ke branch (`git merge main`). Untuk branch yang hanya kamu pakai, `git rebase main` juga boleh.
- Jangan menulis ulang riwayat yang sudah dipakai orang lain. Jangan force-push ke `main` atau branch bersama. Setelah rebase di branch sendiri, pakai `git push --force-with-lease`, bukan `--force`.
- Repo ini memakai **merge commit** (riwayat commit di branch ikut tersimpan), bukan squash. Rapikan commit di branch sendiri sebelum minta review (`git rebase -i main`), misalnya gabungkan commit "perbaiki typo" ke commit asalnya.

## Format commit

Pakai [Conventional Commits 1.0.0](https://www.conventionalcommits.org/id/v1.0.0/) berbahasa Indonesia:

```
tipe(scope)!: ringkasan imperatif singkat

Penjelasan kenapa perubahan ini dibutuhkan (opsional). Jelaskan alasan,
bukan mengulang isi diff. Bungkus baris di 72 karakter.

Closes #123
BREAKING CHANGE: penjelasan apa yang rusak dan cara beralih.
```

**Subjek (baris pertama)**
- `tipe(scope): ringkasan`. Scope boleh dihilangkan.
- Huruf kecil di awal ringkasan, mood imperatif ("tambah", "perbaiki", bukan "menambahkan"), tanpa titik di akhir.
- Target 50 karakter, batas keras 72.

**Isi dan footer**
- Satu baris kosong antara subjek dan isi, dan antara isi dan footer.
- Isi dibungkus di 72 karakter. Wajib bila alasan perubahan tidak jelas dari subjek.
- Footer: `Closes #123` atau `Refs #123` untuk issue, dan `BREAKING CHANGE:` untuk perubahan yang merusak.

**Tipe**

| Tipe | Dipakai untuk |
|---|---|
| `feat` | Fitur baru bagi pengguna |
| `fix` | Perbaikan bug |
| `docs` | Dokumentasi saja |
| `style` | Format kode (spasi, pint, `dart format`), tanpa perubahan perilaku |
| `refactor` | Ubah struktur kode tanpa mengubah perilaku |
| `perf` | Peningkatan kinerja |
| `test` | Menambah atau memperbaiki tes |
| `build` | Dependensi dan sistem build (mis. composer, npm, gradle) |
| `ci` | Konfigurasi CI dan workflow |
| `chore` | Pekerjaan rutin lain yang tidak mengubah kode produksi |
| `revert` | Membatalkan commit sebelumnya |

**Perubahan yang merusak (breaking change).** Tambahkan `!` setelah tipe/scope (`feat(backend)!: …`) dan/atau footer `BREAKING CHANGE:`. Di repo ini yang termasuk: perubahan kontrak API yang menaikkan `api_version`, format payload kartu (`CardPayload.php` dan `card_payload.dart` harus tetap sama), serta migrasi yang mengubah atau menghapus data.

**Scope** (opsional) menyebut area yang berubah: `backend`, `dashboard`, `app`, `deploy`, `docs`, `panduan`, `ci`, `deps`, atau nama modul seperti `scan`.

**Revert.** Gunakan `git revert`, lalu pastikan subjeknya `revert: <subjek commit yang dibatalkan>` dengan footer `Refs: <sha>`.

**Aturan umum**
- Satu commit untuk satu perubahan logis, dan commit tetap bisa dibangun dan lulus tes.
- Commit merge buatan GitHub (`Merge pull request #…`) tidak perlu mengikuti format ini.
- Teks bahasa Indonesia, tetapi nama kode, perintah, dan istilah teknis ditulis apa adanya.

Contoh:

```
fix(app): antre ulang scan saat sinkron gagal

Scan yang gagal dikirim sebelumnya dihapus dari antrean lokal sehingga
absensi hilang bila sinyal putus di tengah sinkron.

Closes #87
```

## Gaya kode

- Backend: ikuti gaya Laravel yang sudah ada (jalankan `./vendor/bin/pint` di folder `backend`).
- Dashboard: React + Inertia + shadcn; pakai komponen yang sudah ada sebelum membuat yang baru.
- App: `dart format` dan `flutter analyze` harus bersih.
- Perubahan perilaku wajib disertai tes.

## Lisensi

Dengan mengirim kontribusi, Anda setuju kontribusi itu dirilis di bawah lisensi yang sama, yaitu [GPL-3.0-or-later](LICENSE).
