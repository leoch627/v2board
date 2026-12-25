<?php

namespace App\Ext\V2node;

/** Another request is downloading the same file right now; the client should retry shortly. */
class PackageBusyException extends \RuntimeException
{
}
