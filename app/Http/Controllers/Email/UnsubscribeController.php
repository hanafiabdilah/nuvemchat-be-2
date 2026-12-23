<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Controller;
use App\Models\BroadcastRecipient;
use App\Services\Email\Ses\CampaignUnsubscribe;
use Illuminate\Http\Request;

/**
 * GET shows the confirmation (scanners open links by themselves); POST
 * unsubscribes — from the page's button or from the mail client's one-click.
 * The signature is checked by the `signed` middleware on both.
 */
class UnsubscribeController extends Controller
{
    public function show(Request $request, int $recipient)
    {
        $row = BroadcastRecipient::with('broadcast.tenant.market', 'broadcast.connection')->find($recipient);

        return $this->page($row, done: $row?->unsubscribed_at !== null);
    }

    public function store(Request $request, int $recipient)
    {
        $row = BroadcastRecipient::with('broadcast.tenant.market', 'broadcast.connection', 'contact')->find($recipient);

        if ($row) {
            CampaignUnsubscribe::apply($row);
        }

        // Gmail and Apple Mail POST here without a person looking — they only
        // read the status code.
        if ($request->input('List-Unsubscribe') === 'One-Click') {
            return response()->noContent(200);
        }

        return $this->page($row, done: true);
    }

    private function page(?BroadcastRecipient $row, bool $done)
    {
        $tenant = $row?->broadcast?->tenant;
        $locale = CampaignUnsubscribe::localeFor($tenant);
        $sender = $row?->broadcast?->getRelationValue('connection')?->name;

        return response()->view('email.unsubscribe', [
            'locale' => $locale,
            'found' => $row !== null,
            'done' => $done,
            'sender' => $sender,
            'address' => $row?->address,
            'action' => request()->fullUrl(),
        ])->header('X-Robots-Tag', 'noindex');
    }
}
