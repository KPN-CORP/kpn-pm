<?php

namespace App\Support;

/**
 * Encode daftar error import untuk kolom `detail_error` (MySQL TEXT, maks 65.535 byte).
 *
 * Jika hasil JSON melebihi batas, entri paling belakang dibuang dan diganti satu
 * entri ringkasan, supaya insert transaksi import tidak gagal dengan
 * "Data too long for column 'detail_error'". Baris lengkap tetap ada di log.
 */
class ImportErrorLog
{
    public const MAX_BYTES = 60000;

    public static function encode(array $errors, int $maxBytes = self::MAX_BYTES): ?string
    {
        $errors = array_values($errors);

        if (empty($errors)) {
            return null;
        }

        $json = json_encode($errors, JSON_UNESCAPED_UNICODE);

        if (strlen($json) <= $maxBytes) {
            return $json;
        }

        $total = count($errors);
        $kept = [];
        $size = 2; // "[]"
        $reserve = 300; // ruang untuk entri ringkasan

        foreach ($errors as $error) {
            $len = strlen(json_encode($error, JSON_UNESCAPED_UNICODE)) + 1;

            if ($size + $len + $reserve > $maxBytes) {
                break;
            }

            $kept[] = $error;
            $size += $len;
        }

        $message = sprintf(
            '%d more error(s) not shown (list too long). See the application log for the full list.',
            $total - count($kept)
        );

        // Halaman goals membaca key 'error', halaman achievement membaca 'message'.
        $kept[] = ['employee_id' => null, 'error' => $message, 'message' => $message];

        return json_encode($kept, JSON_UNESCAPED_UNICODE);
    }
}
