<?php

namespace App\Http\Controllers;

use App\Models\Manifest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ManifestController extends Controller
{
    /**
     * The SCAN form as a PDF, inline, for viewing in the browser or saving.
     * `manifests.image` holds it base64-encoded.
     */
    public function show(Request $request, Manifest $manifest): Response
    {
        abort_unless($request->user()->can('view', $manifest), 403);

        $pdf = filled($manifest->image) ? base64_decode($manifest->image, true) : false;

        abort_if($pdf === false || $pdf === '', 404);

        $filename = 'manifest-'.preg_replace('/[^A-Za-z0-9_-]/', '', $manifest->manifest_number).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
