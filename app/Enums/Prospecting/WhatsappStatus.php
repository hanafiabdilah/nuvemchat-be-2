<?php

namespace App\Enums\Prospecting;

/**
 * How sure we are a prospect can be reached on WhatsApp.
 *
 * Confirmed means the business itself points to the number as WhatsApp — a
 * wa.me link or a number labelled "WhatsApp" on its own website or listing.
 * Probable means a Brazilian mobile number found somewhere: nearly every
 * business mobile there has WhatsApp, but nobody said so.
 */
enum WhatsappStatus: string
{
    case Confirmed = 'confirmed';
    case Probable = 'probable';
    case None = 'none';
}
