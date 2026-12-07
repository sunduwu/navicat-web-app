<?php

declare(strict_types=1);

namespace App\Enums;

enum ConnectionStatus: string
{
    /** The user connected and the server accepted the connection. */
    case Connected = 'connected';

    case Disconnected = 'disconnected';
}
