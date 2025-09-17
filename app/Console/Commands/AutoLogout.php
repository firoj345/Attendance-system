<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;


class AutoLogout extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:auto-logout';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle()
    {

        $request = new \Illuminate\Http\Request();

        // Correct way to resolve controller
        $controller = app(\App\Http\Controllers\Api\AutoClockOutController::class);

        $response = $controller->store($request);

        if (method_exists($response, 'getContent')) {
            $this->info('Response: ' . $response->getContent());
        } else {
            $this->info('Auto logout executed.');
        }
    }
}
