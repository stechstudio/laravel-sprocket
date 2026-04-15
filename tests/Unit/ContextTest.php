<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use STS\Sprocket\Values\Context;

class ContextTest extends TestCase
{
    public function test_context_exposes_three_layers()
    {
        $context = new Context(
            config: ['template' => 'welcome'],
            payload: ['document_id' => 42],
            data: ['validated_at' => '2026-01-01'],
            run: new class extends \STS\Sprocket\Models\WorkflowRun {},
        );

        $this->assertEquals(['template' => 'welcome'], $context->config);
        $this->assertEquals(['document_id' => 42], $context->payload);
        $this->assertEquals(['validated_at' => '2026-01-01'], $context->data);
    }

    public function test_get_searches_data_then_payload()
    {
        $context = new Context(
            config: [],
            payload: ['document_id' => 42, 'source' => 'upload'],
            data: ['source' => 'api'],
            run: new class extends \STS\Sprocket\Models\WorkflowRun {},
        );

        $this->assertEquals('api', $context->get('source'));
        $this->assertEquals(42, $context->get('document_id'));
        $this->assertNull($context->get('missing'));
        $this->assertEquals('fallback', $context->get('missing', 'fallback'));
    }
}
