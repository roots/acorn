<?php

namespace Roots\Acorn\Tests\Test\Stubs;

use Illuminate\Support\ServiceProvider;
use Roots\Acorn\Application;
use RuntimeException;

class ApplicationWithFailingBaseProvider extends Application
{
    protected function registerBaseServiceProviders()
    {
        $this->register(new class($this) extends ServiceProvider {
            public function register()
            {
                throw new RuntimeException('the original error');
            }
        });
    }
}
