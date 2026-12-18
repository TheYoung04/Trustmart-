# Ujian pemulangan barang secara bersemuka

Gunakan pangkalan data ujian, akaun pembeli dan penjual berbeza, serta akaun PTU dalam tiga profil pelayar. Gunakan pembayaran simulasi untuk ujian dalam talian. Jangan tandakan wang telah diserahkan pada pesanan sebenar tanpa penyerahan wang.

## Aliran tunai

1. Pembeli membuka **Pesanan Saya → Laporkan Masalah** pada pesanan tunai yang telah dibayar dan disahkan. Masukkan butiran kerosakan dan hantar aduan.
2. PTU membuka **Urus Aduan → Selesaikan / Kemas Kini**. Pilih **Memihak Pembeli**, status **Selesai**, nilai pulangan dan **Ya** untuk pemulangan barang. Semak bahawa satu rekod menunggu muncul di **Pulangan Barang**. Keputusan aduan telah dibuat, tetapi wang belum diserahkan.
3. Pembeli membuka **Pesanan Saya → Pulangan Barang** dan memilih **Hubungi Penjual** untuk menetapkan tempat serahan. Selepas menyerahkan barang, lampirkan gambar pilihan dan tekan **Barang Telah Dipulangkan**.
4. Penjual membuka **Pesanan Diterima → Pulangan Barang**. Jika ada masalah, pilih **Laporkan Isu** dan nyatakan sebab. PTU perlu dapat melihat sebab dan masa laporan. Selepas menerima barang dan menyelesaikan isu, tekan **Barang Telah Diterima**.
5. PTU membuka **Pulangan Barang**, menyemak masa penyerahan, masa penerimaan, gambar dan laporan isu. Pilih **Sahkan Pulangan**. Semak tab **Sejarah**. Bayaran balik tunai masih tertunggak.
6. Selepas wang benar-benar diserahkan, PTU membuka **Pulangan Wang** dan memilih **Tandakan Telah Diserahkan** dalam senarai manual. Kedua-dua pihak menekan **Muat semula** untuk menyemak status akhir.

## Ujian tambahan

| Senario | Keputusan yang dijangka |
|---|---|
| PTU cuba mengesahkan sebelum penjual menerima barang | Pengesahan ditolak. Bayaran kekal ditahan. |
| Pengguna lain membuka rekod atau cuba membuat pengesahan | Rekod tidak dipaparkan dan tindakan ditolak. |
| Gambar melebihi 5 MB atau rosak | Permintaan ditolak. Pembeli boleh mencuba semula. |
| Tiada gambar | Penyerahan boleh direkodkan. |
| Pengesahan dihantar dua kali | Masa dan bukti asal kekal. |
| Pemulangan dikecualikan oleh PTU | Sebab wajib diisi. Pengecualian direkodkan dalam sejarah. |
| Bayaran dalam talian | Semakan PTU memulakan proses bayaran balik. Semak hasil di Pulangan Wang. |
| Pulangan sebahagian | Jumlah yang diluluskan sahaja dipulangkan. Pembayaran asal tidak dilabel sebagai pulangan penuh. |
| Migrasi v18 dijalankan dua kali | Tiada rekod berganda bagi kes tunai lama yang dipulihkan. |
