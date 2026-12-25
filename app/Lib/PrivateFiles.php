<?php

namespace App\Lib;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Papers of people: ID pictures, licences, papers of a car, face checks, extra sign-up files, photos sent with a refund. They
 * live on the 'papers' disk (storage/app/papers), which no web address reaches. A paper opens only
 * through a signed address that stops working after a while, given to the person themself and to staff.
 */
class PrivateFiles
{
    public const FOLDERS = ['driver/identity', 'driver/document', 'driver/face-verification', 'customer/identity', 'customer/document',
        'employee/identity', 'employee/document', 'vehicle/document', 'user/additional-data',
        'store/refund'];

    private const MINUTES = 120;

    public static function has(?string $dir): bool
    {
        $dir = trim((string)$dir, '/');
        foreach (self::FOLDERS as $folder) {
            if ($dir === $folder || str_starts_with($dir, $folder . '/')) {
                return true;
            }
        }
        return false;
    }

    /** The disk a folder is on: pictures everybody may see stay on 'public'. */
    public static function disk(?string $dir): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(self::has($dir) ? 'papers' : 'public');
    }

    /** An address for one paper, for two hours. Null when there is no name. */
    public static function url(string $dir, ?string $name): ?string
    {
        return blank($name) ? null : URL::temporarySignedRoute('papers.show', now()->addMinutes(self::MINUTES), ['path' => trim($dir, '/') . '/' . $name]);
    }

    /** The addresses of a list of papers, in the same order. */
    public static function urls(string $dir, mixed $names): array
    {
        return array_values(array_filter(array_map(fn($n) => self::url($dir, is_string($n) ? $n : null), is_array($names) ? $names : [])));
    }

    /**
     * Files of the private folders that are still in the public folder go to the papers disk.
     * Returns how many moved; safe to run again.
     */
    public static function moveOld(): int
    {
        $moved = 0;
        $from = Storage::disk('public');
        $to = Storage::disk('papers');
        foreach (self::FOLDERS as $folder) {
            foreach ($from->allFiles($folder) as $file) {
                if ($to->exists($file) || $to->writeStream($file, $from->readStream($file))) {
                    if ($to->size($file) === $from->size($file)) {
                        $from->delete($file);
                        $moved++;
                    }
                }
            }
            if ($from->exists($folder) && !$from->allFiles($folder)) {
                $from->deleteDirectory($folder);
            }
        }
        return $moved;
    }

    /** How many papers are still in the public folder. */
    public static function stillPublic(): int
    {
        return array_sum(array_map(fn($folder) => count(Storage::disk('public')->allFiles($folder)), self::FOLDERS));
    }
}
