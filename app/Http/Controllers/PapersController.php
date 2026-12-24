<?php

namespace App\Http\Controllers;

use App\Lib\PrivateFiles;

/** One private paper, through the signed address made by PrivateFiles::url. */
class PapersController extends Controller
{
    public function show(string $path)
    {
        abort_if(str_contains($path, '..') || !PrivateFiles::has(dirname($path)), 404);
        $disk = PrivateFiles::disk(dirname($path));
        abort_unless($disk->exists($path), 404);
        // Never kept by a cache, never guessed as a page: only pictures and PDFs open in the browser, the rest downloads.
        $opens = in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'], true);
        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex'], $opens ? 'inline' : 'attachment');
    }
}
