<?php

namespace App\Http\Controllers;

use App\Jobs\WarmUpEmailWorker;
use App\Models\Invoice;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class EmailWorkerWarmUpController extends Controller
{
    /**
     * How long one warm-up covers every organization. The worker is shared,
     * and an idle instance stays up for several minutes, so a second warm-up
     * inside this would only take the slot a real send could use.
     */
    public const SECONDS = 60;

    /**
     * Wake the queue worker before an email about this document is sent. See
     * WarmUpEmailWorker.
     */
    public function store(Invoice $invoice): Response
    {
        $this->authorize('send', $invoice);

        if (Cache::add('email-worker:warm-up', true, self::SECONDS)) {
            WarmUpEmailWorker::dispatch();
        }

        return response()->noContent();
    }
}
