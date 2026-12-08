<?php

namespace App\Enums\Crm;

/** The kinds of value a workspace's own CRM field may hold. */
enum CustomFieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
    case Select = 'select';
    case Boolean = 'boolean';
    case Url = 'url';
    // A phone (usually a WhatsApp number), stored as digits with the country
    // code. Lists draw it short and clicking it starts a conversation inside
    // Pingly.
    case Phone = 'phone';
    // An e-mail address. Clicking it opens Pingly's composer.
    case Email = 'email';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $type) => $type->value, self::cases());
    }

    /**
     * The kinds a text field may become later. Text holds anything, so
     * turning it into one of these never loses a stored value: a value that
     * does not fit is still shown as it was typed.
     *
     * @return list<string>
     */
    public static function fromText(): array
    {
        return [self::Phone->value, self::Email->value];
    }
}
