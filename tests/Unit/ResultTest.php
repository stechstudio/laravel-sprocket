<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use STS\Sprocket\Values\Result;

class ResultTest extends TestCase
{
    public function test_succeed()
    {
        $result = Result::succeed(['key' => 'value']);

        $this->assertTrue($result->succeeded());
        $this->assertFalse($result->failed());
        $this->assertFalse($result->suspended());
        $this->assertEquals(['key' => 'value'], $result->data);
    }

    public function test_succeed_with_no_data()
    {
        $result = Result::succeed();

        $this->assertTrue($result->succeeded());
        $this->assertEquals([], $result->data);
    }

    public function test_fail()
    {
        $result = Result::fail('Something went wrong');

        $this->assertTrue($result->failed());
        $this->assertFalse($result->succeeded());
        $this->assertFalse($result->suspended());
        $this->assertEquals('Something went wrong', $result->error);
    }

    public function test_suspend_with_event()
    {
        $result = Result::suspend(
            event: 'App\\Events\\DocumentApproved',
            match: ['document_id' => 42],
        );

        $this->assertTrue($result->suspended());
        $this->assertFalse($result->succeeded());
        $this->assertFalse($result->failed());
        $this->assertEquals('App\\Events\\DocumentApproved', $result->event);
        $this->assertEquals(['document_id' => 42], $result->match);
    }

    public function test_suspend_with_poll()
    {
        $result = Result::suspend(
            poll: 'App\\Polls\\CheckStatus',
            every: 300,
        );

        $this->assertTrue($result->suspended());
        $this->assertEquals('App\\Polls\\CheckStatus', $result->poll);
        $this->assertEquals(300, $result->every);
    }

    public function test_suspend_with_timeout()
    {
        $timeout = new \DateTimeImmutable('+7 days');

        $result = Result::suspend(
            event: 'App\\Events\\DocumentApproved',
            match: ['document_id' => 42],
            timeout: $timeout,
            onTimeout: 'App\\Steps\\EscalateToManager',
        );

        $this->assertTrue($result->suspended());
        $this->assertEquals($timeout, $result->timeout);
        $this->assertEquals('App\\Steps\\EscalateToManager', $result->onTimeout);
    }

    public function test_suspend_with_all_options()
    {
        $timeout = new \DateTimeImmutable('+7 days');

        $result = Result::suspend(
            event: 'App\\Events\\ContractSigned',
            match: ['contract_id' => 1],
            poll: 'App\\Polls\\CheckDocuSign',
            every: 3600,
            timeout: $timeout,
            onTimeout: 'App\\Steps\\SendReminder',
        );

        $this->assertTrue($result->suspended());
        $this->assertEquals('App\\Events\\ContractSigned', $result->event);
        $this->assertEquals(['contract_id' => 1], $result->match);
        $this->assertEquals('App\\Polls\\CheckDocuSign', $result->poll);
        $this->assertEquals(3600, $result->every);
        $this->assertEquals($timeout, $result->timeout);
        $this->assertEquals('App\\Steps\\SendReminder', $result->onTimeout);
    }
}
