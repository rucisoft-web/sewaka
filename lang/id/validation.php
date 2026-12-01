<?php

// Pesan validasi berbahasa Indonesia (aturan 11). Kunci yang tidak ada jatuh ke bahasa Inggris.
return [
    'array' => ':Attribute harus berupa daftar.',
    'boolean' => ':Attribute harus benar atau salah.',
    'date' => ':Attribute bukan tanggal yang valid.',
    'email' => ':Attribute harus berupa alamat email yang valid.',
    'exists' => ':Attribute yang dipilih tidak valid.',
    'in' => ':Attribute yang dipilih tidak valid.',
    'integer' => ':Attribute harus berupa bilangan bulat.',
    'max' => [
        'array' => ':Attribute maksimal berisi :max item.',
        'numeric' => ':Attribute maksimal :max.',
        'string' => ':Attribute maksimal :max karakter.',
    ],
    'min' => [
        'array' => ':Attribute minimal berisi :min item.',
        'numeric' => ':Attribute minimal :min.',
        'string' => ':Attribute minimal :min karakter.',
    ],
    'password' => [
        'letters' => ':Attribute harus mengandung setidaknya satu huruf.',
        'mixed' => ':Attribute harus mengandung huruf besar dan huruf kecil.',
        'numbers' => ':Attribute harus mengandung setidaknya satu angka.',
        'symbols' => ':Attribute harus mengandung setidaknya satu simbol.',
        'uncompromised' => ':Attribute ini pernah muncul dalam kebocoran data. Pilih kata sandi lain.',
    ],
    'regex' => 'Format :attribute tidak valid.',
    'required' => ':Attribute wajib diisi.',
    'required_if' => ':Attribute wajib diisi bila :other bernilai :value.',
    'string' => ':Attribute harus berupa teks.',
    'ulid' => ':Attribute harus berupa ULID.',
    'unique' => ':Attribute sudah dipakai.',

    'attributes' => [
        'password' => 'kata sandi',
        'name' => 'nama',
        'email' => 'email',
        'username' => 'nama pengguna',
        'phone' => 'telepon',
        'department_id' => 'department',
        'roles' => 'peran',
        'channel' => 'saluran undangan',
        'reason' => 'alasan',
        'status' => 'status',
        'code' => 'kode',
        'login' => 'email atau nama pengguna',
    ],
];
