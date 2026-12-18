<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Limit upload "Supporting documents" appraisal untuk satu karyawan (lihat config/appraisal.php).
 */
class AppraisalUploadLimit
{
    private const MB = 1024 * 1024;

    /**
     * @param  int|null  $perSaveMb  null = tidak ada batas per simpan (limit default)
     */
    private function __construct(
        public readonly int $totalMb,
        public readonly ?int $perSaveMb,
    ) {}

    /**
     * Limit untuk user yang login (yang meng-upload), bukan pemilik appraisal.
     */
    public static function forUploader(): self
    {
        $large = config('appraisal.large_upload');
        $employeeId = Auth::user()?->employee_id;
        $employeeId = $employeeId === null ? null : (string) $employeeId;

        if ($large['enabled'] && is_string($employeeId) && in_array($employeeId, $large['employees'], true)) {
            return new self($large['total_mb'], min($large['per_save_mb'], $large['total_mb']));
        }

        return new self(config('appraisal.default_total_mb'), null);
    }

    /** Rule validasi per file. */
    public function fileRule(): string
    {
        $maxKb = ($this->perSaveMb ?? $this->totalMb) * 1024;

        return "file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png|max:$maxKb";
    }

    /** Pesan validasi per file; :attribute = nama file (lihat fileAttributes()). */
    public const FILE_MESSAGES = [
        'attachment.*.mimes' => 'File :attribute is not a valid :values file. Its content does not match its extension; re-download or re-save the file, then upload again.',
        'attachment.*.max'   => 'File :attribute is larger than the allowed size.',
    ];

    /**
     * Nama file asli sebagai nama atribut, supaya error tampil "File laporan.pdf ..." bukan "attachment.4".
     *
     * @return array<string, string>
     */
    public static function fileAttributes(Request $request): array
    {
        $names = [];
        foreach (Arr::wrap($request->file('attachment')) as $i => $file) {
            if ($file instanceof UploadedFile) {
                // Pesan ditampilkan Swal (HTML): buang < > dari nama file
                $names["attachment.$i"] = '"' . str_replace(['<', '>'], '', $file->getClientOriginalName()) . '"';
            }
        }

        return $names;
    }

    /**
     * Tolak request kalau file baru membuat total (kept + baru) atau ukuran per simpan melewati limit.
     *
     * Tanpa file baru selalu lolos: appraisal yang filenya sudah di atas limit (misalnya setelah switch
     * dimatikan) tetap bisa disimpan, hanya tidak bisa ditambah file.
     *
     * @param  array<int, string>  $kept  path web file lama yang dipertahankan ("storage/files/docs_pa/xxx.ext")
     *
     * @throws ValidationException
     */
    public function validate(Request $request, array $kept = []): void
    {
        $newBytes = self::bytes($request->file('attachment'));

        if ($newBytes > 0) {
            $disk = Storage::disk('public');
            $keptBytes = array_sum(array_map(function ($webPath) use ($disk) {
                $diskPath = Str::after($webPath, 'storage/');

                return $disk->exists($diskPath) ? $disk->size($diskPath) : 0;
            }, $kept));

            if ($keptBytes + $newBytes > $this->totalMb * self::MB) {
                throw ValidationException::withMessages(['attachment' => "Total file size exceeds {$this->totalMb}MB."]);
            }
        }

        // File achievement bulanan ikut terkirim di request yang sama
        if ($this->perSaveMb !== null && self::bytes($request->allFiles()) > $this->perSaveMb * self::MB) {
            throw ValidationException::withMessages(['attachment' => "New files exceed {$this->perSaveMb}MB per save. Save as draft first, then add the rest."]);
        }
    }

    private static function bytes(mixed $files): int
    {
        return array_sum(array_map(
            fn ($file) => $file instanceof UploadedFile ? (int) $file->getSize() : 0,
            Arr::flatten(Arr::wrap($files))
        ));
    }
}
