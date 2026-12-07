<?php

namespace FacuM\EfficientQueues\Tests\Integration;

use FacuM\EfficientQueues\Events\ZygoteSealed;
use FacuM\EfficientQueues\Forking\ForkSafetyException;
use FacuM\EfficientQueues\Forking\ForkSafetyGuard;
use FacuM\EfficientQueues\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;

class ForkSafetyGuardTest extends TestCase
{
    public function testStrictModeRejectsAnOpenSocketInTheZygote()
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

        try {
            $this->app->make(ForkSafetyGuard::class)->seal();
            $this->fail('The open socket should have failed the fork-safety audit.');
        } catch (ForkSafetyException $exception) {
            $this->assertStringContainsString('Open sockets remain in the zygote', $exception->getMessage());
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function testArtisanRejectsSocketsOpenedByASealedListenerBeforeForking()
    {
        $pair = array();
        $this->app['events']->listen(ZygoteSealed::class, function () use (&$pair) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        });

        try {
            $this->expectException(ForkSafetyException::class);
            $this->expectExceptionMessage('Open sockets remain in the zygote');
            Artisan::call('queue:cow-work', array('--max-time' => 1));
        } finally {
            foreach ($pair as $stream) {
                fclose($stream);
            }
        }
    }

    public function testAnActiveDatabaseTransactionCannotCrossTheForkBoundary()
    {
        $databasePath = tempnam(sys_get_temp_dir(), 'efficient-queues-transaction-');
        $this->app['config']->set('database.default', 'sqlite');
        $this->app['config']->set('database.connections.sqlite', array(
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
        ));
        $connection = $this->app['db']->connection('sqlite');
        $connection->beginTransaction();

        try {
            $this->app->make(ForkSafetyGuard::class)->seal();
            $this->fail('The active transaction should have failed the fork-safety audit.');
        } catch (ForkSafetyException $exception) {
            $this->assertStringContainsString('active database transaction', $exception->getMessage());
        } finally {
            $connection->rollBack();
            @unlink($databasePath);
        }
    }
}
