<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Email\EmailHtml;
use Illuminate\Http\Request;

/**
 * What an HTML e-mail becomes once cleaned, for the preview next to the code.
 *
 * The preview shows the server's version, not the person's raw code: a
 * script, a form or a data: image is removed before sending, and a preview
 * that kept them would promise a mail nobody receives.
 */
class EmailPreviewController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'html' => ['nullable', 'string', 'max:'.EmailHtml::MAX_LENGTH],
        ]);

        $document = EmailHtml::clean($data['html'] ?? '', EmailHtml::FORMAT_HTML);

        return response()->json(['data' => [
            'html' => $document,
            'text' => $document !== null ? EmailHtml::toText($document) : '',
        ]]);
    }
}
