<?php

namespace App\Modules\HRIS\Reimbursement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ReimbursementFiles
{
    // New files share the transaction of their metadata. Old paths still refer to the private disk.
    private const PREFIX = 'db:';

    public static function put(string $path, string $bytes): string
    {
        $key = self::PREFIX.$path;
        DB::table('reimbursement_files')->insert(['path' => $key, 'content_base64' => base64_encode($bytes)]);
        return $key;
    }

    public static function read(string $path): string
    {
        if (str_starts_with($path, self::PREFIX)) {
            $encoded = DB::table('reimbursement_files')->where('path', $path)->value('content_base64');
            abort_if($encoded === null, 404);
            return base64_decode($encoded);
        }

        $bytes = Storage::disk('local')->get($path);
        abort_if($bytes === null, 404);
        return $bytes;
    }

    public static function delete(string $path): void
    {
        if (str_starts_with($path, self::PREFIX)) {
            DB::table('reimbursement_files')->where('path', $path)->delete();
        } else {
            DB::afterCommit(fn () => Storage::disk('local')->delete($path));
        }
    }
}
