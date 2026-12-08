<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Email\EmailHtml;
use Illuminate\Http\Request;

/**
 * The person's own e-mail signature. No permission: it is theirs, like their
 * avatar. The dashboard places it under the editor when a mail is written,
 * where it can still be changed or removed for that one mail — the server
 * never appends it on its own, so what is sent is what was on the screen.
 */
class EmailSignatureController extends Controller
{
    public function show(Request $request)
    {
        return response()->json(['data' => $this->present($request->user())]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'html' => ['nullable', 'string', 'max:20000'],
            'in_replies' => ['required', 'boolean'],
        ]);

        $user = $request->user();
        $user->forceFill([
            'email_signature' => EmailHtml::sanitize($data['html'] ?? null),
            'email_signature_in_replies' => $data['in_replies'],
        ])->save();

        return response()->json(['data' => $this->present($user)]);
    }

    /** @return array{html: string|null, in_replies: bool} */
    private function present($user): array
    {
        return [
            'html' => $user->email_signature,
            'in_replies' => (bool) ($user->email_signature_in_replies ?? true),
        ];
    }
}
