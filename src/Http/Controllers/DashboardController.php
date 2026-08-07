<?php

namespace FacuM\EfficientQueues\Http\Controllers;

use FacuM\EfficientQueues\Telemetry\TelemetryStoreFactory;
use Illuminate\Routing\Controller;

class DashboardController extends Controller
{
    private $factory;

    public function __construct(TelemetryStoreFactory $factory)
    {
        $this->factory = $factory;
    }

    public function index()
    {
        return view('efficient-queues::dashboard', array(
            'pollMilliseconds' => (int) config('efficient-queues.dashboard.poll_milliseconds', 2000),
            'apiUrl' => url(trim(config('efficient-queues.dashboard.path', 'efficient-queues'), '/') . '/api/snapshot'),
        ));
    }

    public function snapshot()
    {
        try {
            $snapshot = $this->factory->make()->snapshot(100);
            $snapshot['generated_at'] = gmdate('Y-m-d\TH:i:s\Z');
            return response()->json($snapshot);
        } catch (\Throwable $exception) {
            return response()->json(array(
                'available' => false,
                'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'error' => 'Telemetry storage is unavailable. Run the published migrations or verify the configured connection.',
            ), 503);
        }
    }
}
