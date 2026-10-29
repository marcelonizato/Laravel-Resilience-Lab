<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('outbox:publish')->everySecond()->withoutOverlapping(10);
Schedule::command('webhooks:scan')->everySecond()->withoutOverlapping(10);
Schedule::command('payments:reconcile')->everyFifteenSeconds()->withoutOverlapping(30);
Schedule::command('operations:recover-leases')->everyFifteenSeconds()->withoutOverlapping(30);
Schedule::command('outbox:prune')->daily();
Schedule::command('integration-attempts:prune')->daily();
Schedule::command('http-observations:prune')->daily();
