<?php

namespace App\Enums;

enum PaymentActivityEvent: string
{
    case RECORDED = 'recorded';
    case EDITED = 'edited';
    case DELETED = 'deleted';
}
