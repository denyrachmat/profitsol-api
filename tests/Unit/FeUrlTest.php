<?php

namespace Tests\Unit;

use App\Support\FeUrl;
use Tests\TestCase;

class FeUrlTest extends TestCase
{
    public function test_link_uses_history_mode_without_hash(): void
    {
        config(['app.fe_url' => 'https://intranet.sumitronics-indonesia.com']);

        $this->assertSame(
            'https://intranet.sumitronics-indonesia.com/ams/approvalAction/token/hist',
            FeUrl::link('ams/approvalAction/token/hist')
        );
    }

    public function test_legacy_hash_base_is_normalised(): void
    {
        config(['app.fe_url' => 'https://intranet.sumitronics-indonesia.com/#']);

        $this->assertSame(
            'https://intranet.sumitronics-indonesia.com/ams/approvalAction/token/hist',
            FeUrl::link('/ams/approvalAction/token/hist')
        );
    }

    public function test_empty_path_returns_base_only(): void
    {
        config(['app.fe_url' => 'https://intranet.sumitronics-indonesia.com/']);

        $this->assertSame('https://intranet.sumitronics-indonesia.com', FeUrl::link());
    }
}
