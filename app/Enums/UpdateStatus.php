<?php

namespace App\Enums;

enum UpdateStatus: string
{
    case Pending = 'pending';
    case Processed = 'processed';
    case Failed = 'failed';
}
