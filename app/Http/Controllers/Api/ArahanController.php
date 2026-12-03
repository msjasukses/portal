<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AbsensiBarcode;
use App\Support\LogoSekolah;
use App\Support\PenjajakTetangga;
use App\Support\RilisAplikasi;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Peta modul yang dipajang aplikasi ponsel.
 *
 * Gunanya satu: operator cukup mengetik alamat portal — hanya IP atau domain,
 * tanpa subfolder — lalu aplikasi menemukan sendiri menu apa saja yang hidup
 * dan di mana aplikasi ujian berada. Menambah atau mematikan satu menu jadi
 * urusan server, bukan alasan membangun ulang APK.
 *
 * Endpoint ini dipanggil sebelum siswa masuk, jadi ia tidak boleh pernah
 * gagal: nama sekolah yang perlu menengok database aplikasi lain dibungkus
 * rescue(), dan kalau database itu mati namanya sekadar kosong.
 */
class ArahanController extends Controller
{
    public function __construct(
        private AbsensiBarcode $barcode,
        private RilisAplikasi $rilis,
        private LogoSekolah $logo,
        private PenjajakTetangga $tetangga,
    ) {}

    public function __invoke(): JsonResponse
    {
        // Dari UJIAN_URL bila diisi; kalau tidak, dicari sendiri di host yang
        // sama. Operator cukup mengetik satu alamat - alamat portal - dan
        // sisanya ditemukan, termasuk oleh sekolah yang tidak pernah tahu ada
        // berkas .env.
        $ujian = (string) $this->tetangga->ujian();

        return response()->json([
            'ok' => true,
            'aplikasi' => 'Portal Siswa',
            'versi_api' => 1,
            'sekolah' => $this->namaSekolah(),
            'portal_url' => rtrim(url('/'), '/'),

            // Logo sekolah milik Data Center, disajikan lewat portal. Null
            // berarti sekolah ini belum mengunggahnya — aplikasi memakai logo
            // bawaannya, dan itu keadaan yang sah, bukan kegagalan.
            'logo_url' => $this->logo->ada() ? url('api/v1/logo') : null,

            // Alamat aplikasi ujian, lengkap dengan subfoldernya. Aturan
            // ujiannya tetap milik aplikasi ujian; portal hanya menunjukkan
            // jalan. Kosong = menu ujian disembunyikan aplikasi.
            'ujian_url' => $ujian !== '' ? rtrim($ujian, '/') : null,

            // Jalan lokal (IP sekolah) dan online (domain) ke server yang sama,
            // bila admin mengisi keduanya. Aplikasi berpindah sendiri di
            // antara keduanya; null = hanya ada satu jalan.
            'jalur' => $this->tetangga->jalur(),

            'menu' => $this->menu(),

            // Versi APK terbaru, bila sekolah ini sudah mengunggahnya. Diletakkan
            // di sini, bukan di endpoint tersendiri, karena arahan sudah
            // dipanggil sekali tiap aplikasi dibuka dan tidak menuntut token:
            // aplikasi yang terlalu tua untuk bisa masuk justru yang paling
            // perlu diberi tahu, dan pemeriksaan yang menuntut login akan
            // gagal tepat pada kasus itu.
            'pembaruan' => $this->rilis->manifes(),
        ]);
    }

    /**
     * Menu yang hidup, urut seperti sidebar portal di peramban.
     *
     * @return list<array{kunci: string, label: string, ikon: string, jalur: string}>
     */
    private function menu(): array
    {
        $menu = [
            ['kunci' => 'dashboard', 'label' => 'Ringkasan', 'ikon' => 'grid', 'jalur' => '/api/v1/dashboard'],
        ];

        // Absen barcode ikut mati hanya bila kunci aplikasi Absensi belum diisi
        // — aturan yang sama dengan menu Absen Barcode di peramban. Alamat yang
        // belum ketemu tidak menghilangkan menunya.
        if ($this->barcode->aktif()) {
            $menu[] = ['kunci' => 'absen', 'label' => 'Absen Barcode', 'ikon' => 'key', 'jalur' => '/api/v1/absen'];
        }

        return [
            ...$menu,
            ['kunci' => 'absensi', 'label' => 'Absensi Bulanan', 'ikon' => 'calendar', 'jalur' => '/api/v1/absensi'],
            ['kunci' => 'agenda', 'label' => 'Agenda Mengajar', 'ikon' => 'clock', 'jalur' => '/api/v1/agenda'],
            ['kunci' => 'tugas', 'label' => 'Tugas', 'ikon' => 'file-text', 'jalur' => '/api/v1/tugas'],
            ['kunci' => 'materi', 'label' => 'Materi Online', 'ikon' => 'book', 'jalur' => '/api/v1/materi'],
            ...$this->katalogBuku(),
            ['kunci' => 'jurnal-pkl', 'label' => 'Jurnal PKL', 'ikon' => 'briefcase', 'jalur' => '/api/v1/jurnal-pkl'],
            ['kunci' => 'prestasi', 'label' => 'Prestasi', 'ikon' => 'award', 'jalur' => '/api/v1/prestasi'],
            ['kunci' => 'pelanggaran', 'label' => 'Pelanggaran', 'ikon' => 'shield', 'jalur' => '/api/v1/pelanggaran'],
        ];
    }

    /**
     * Menu katalog buku, bila aplikasi Kurikulum di sekolah ini memang punya
     * katalognya. Katalog buku digital baru ada pada Kurikulum terbaru, jadi
     * sekolah yang belum memperbaruinya tidak boleh dipajangi menu yang pasti
     * gagal dibuka. Seperti seluruh arahan, kegagalan database pun tidak boleh
     * menjatuhkan endpoint ini — jadi jawabannya "tidak ada".
     *
     * @return list<array{kunci: string, label: string, ikon: string, jalur: string}>
     */
    private function katalogBuku(): array
    {
        $ada = rescue(
            fn () => Schema::connection('kurikulum')->hasTable('buku_digital'),
            false,
            report: false,
        );

        return $ada
            ? [['kunci' => 'katalog-buku', 'label' => 'Katalog Buku', 'ikon' => 'library', 'jalur' => '/api/v1/katalog-buku']]
            : [];
    }

    /**
     * Nama sekolah yang dipajang aplikasi di kepala beranda.
     *
     * Data Center lebih dulu, karena di sanalah operator mengisi profil
     * sekolah — dan dari sana pula logo yang dipajang aplikasi diambil. Satu
     * identitas sebaiknya punya satu sumber: nama dari satu aplikasi dan logo
     * dari aplikasi lain berarti sekolah yang berganti nama tampil setengah
     * berganti, dan tidak seorang pun tahu harus menyuntingnya di mana.
     *
     * Kurikulum tetap jadi cadangan. Ada pemasangan yang profil Data
     * Center-nya belum diisi sementara identitas di Kurikulum sudah benar,
     * dan mereka tidak boleh mendadak kehilangan namanya hanya karena
     * urutannya berubah.
     */
    private function namaSekolah(): string
    {
        $dariDatacenter = rescue(
            fn () => DB::connection('datacenter')->table('sekolah')->value('nama_sekolah'),
            null,
            report: false,
        );

        $dariKurikulum = rescue(
            fn () => DB::connection('kurikulum')->table('identitas_sekolah')->value('nama_sekolah'),
            null,
            report: false,
        );

        return (string) (
            $dariDatacenter ?: $dariKurikulum ?: setting('site_name', config('app.name'))
        );
    }
}
