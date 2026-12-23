<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BroadcastRecipientResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'address' => $this->address,
            'name' => $this->displayName(),
            'status' => $this->status->value,
            // The platform's own words when it refused, or ours when we chose
            // not to ask. Shown verbatim: paraphrasing a Meta error code is how
            // an operator ends up unable to look it up.
            'error' => $this->error,
            'attempts' => (int) $this->attempts,
            'sent_at' => $this->sent_at?->toIso8601String(),
            // Lets the dashboard link a delivered row straight to the thread it
            // opened.
            'conversation_id' => $this->conversation_id,
            // E-mail campaigns only (Amazon SES events + our unsubscribe link).
            'email' => $this->provider_message_id !== null || $this->unsubscribed_at !== null ? [
                'delivered_at' => $this->delivered_at?->toIso8601String(),
                'opened_at' => $this->opened_at?->toIso8601String(),
                'open_count' => (int) $this->open_count,
                'clicked_at' => $this->clicked_at?->toIso8601String(),
                'click_count' => (int) $this->click_count,
                'bounced_at' => $this->bounced_at?->toIso8601String(),
                'bounce_type' => $this->bounce_type,
                'complained_at' => $this->complained_at?->toIso8601String(),
                'unsubscribed_at' => $this->unsubscribed_at?->toIso8601String(),
                'billing' => $this->billing,
            ] : null,
            'contact' => ContactResource::make($this->whenLoaded('contact')),
        ];
    }
}
