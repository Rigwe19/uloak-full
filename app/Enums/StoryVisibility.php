<?php

namespace App\Enums;

enum StoryVisibility: string
{
    /** Free preview for every viewer. */
    case Normal = 'normal';

    /** Requires a subscription to the story's creator (or a pass slot). */
    case Paid = 'paid';

    /** Requires the VIP level of that subscription. */
    case Vip = 'vip';
}
