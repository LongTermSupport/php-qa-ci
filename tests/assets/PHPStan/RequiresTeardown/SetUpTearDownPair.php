<?php

declare(strict_types=1);

namespace LTS\PHPQA\Tests\Assets\PHPStan\RequiresTeardown;

/**
 * Fixture: setUp() creates, and the class's tearDown() releases, itself or through a
 * method of the class it calls.
 *
 * @internal
 */
final class SetUpTearDownPair
{
    private ScratchDatabase $database;

    private StartedProcess $process;

    protected function setUp(): void
    {
        $this->database = ScratchDatabase::create();
        $this->process  = new StartedProcess();
    }

    protected function tearDown(): void
    {
        $this->database->drop();
        $this->stopTheProcess();
    }

    public function testUsesTheDatabase(): void
    {
        $this->database->query();
    }

    private function stopTheProcess(): void
    {
        $this->process->stop();
    }
}
