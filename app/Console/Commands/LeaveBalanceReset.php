<?php

namespace App\Console\Commands;

use Illuminate\Http\Request;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use App\Http\Controllers\LeaveBalanceResetController;

class LeaveBalanceReset extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:leave-balance-reset';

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
        $controller = app(LeaveBalanceResetController::class);

        $response = $controller->store($request);

        if (method_exists($response, 'getContent')) {
            $this->info('Response: ' . $response->getContent());
        } else {
            $this->info('Leave balance reset executed.');
        }
    }
}
