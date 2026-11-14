<?php

namespace App\Http\Controllers\API\CMS;

use App\Http\Controllers\API\PORTAL\BaseController as BaseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaController extends BaseController
{
    /**
     * Upload an image (page-builder gallery/image widgets) and return a public
     * URL. Storing a link instead of base64 keeps page saves small (base64
     * balloons the JSON payload and blows past PHP's post_max_size).
     */
    public function uploadImage(Request $request)
    {
        $request->validate([
            'file' => 'required|file|image:allow_svg|max:10240', // up to 10 MB
        ]);

        $file = $request->file('file');

        $extension = strtolower(
            $file->getClientOriginalExtension() ?: ($file->guessExtension() ?: 'png')
        );

        // Keep the stored extension whitelisted/safe.
        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'avif'];
        if (!in_array($extension, $allowed, true)) {
            $extension = 'png';
        }

        $folder = 'cms/images/' . date('Y/m');
        $name = 'img_' . Str::random(40) . '.' . $extension;

        $path = $file->storeAs($folder, $name, 'public');

        $url = Storage::disk('public')->url($path);

        return $this->handleResponse([
            'url' => $url,
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
        ], 'Image uploaded successfully');
    }
}
