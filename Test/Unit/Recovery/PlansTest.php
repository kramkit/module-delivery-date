<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Recovery;

use KramKit\DeliveryDate\Model\Recovery\Plans;
use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class PlansTest extends TestCase
{
    private const PLAN = [
        'store' => 4, 'owner' => 2, 'date' => '2027-01-15', 'timezone' => 'Europe/Paris',
        'rows' => [[
            'id' => 12, 'number' => 'Private reference', 'store' => 'Private label',
            'store_id' => 4, 'revision' => 3, 'slot' => '', 'date' => '2027-01-18',
            'new_slot' => '10:00-12:00', 'notify' => false, 'issue' => '',
        ]],
    ];

    private Session $session;
    private Plans $plans;

    protected function setUp(): void
    {
        $this->session = new class extends Session {
            public array $pending = [];

            public function __construct()
            {
            }

            public function getData($key = '', $clear = false)
            {
                return $this->pending;
            }

            public function setData($key, $value)
            {
                $this->pending = $value;
            }
        };
        $this->plans = new Plans($this->session);
    }

    public function testReviewIsBoundToOneAdminAndOneUse(): void
    {
        $token = $this->plans->remember(self::PLAN, 7);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $token);
        $this->denied($token, 4);
        $plan = $this->plans->consume($token, 7);
        self::assertSame(3, $plan['moves'][12]['revision']);
        self::assertSame('10:00-12:00', $plan['moves'][12]['new_slot']);
        self::assertStringNotContainsString('Private', json_encode($plan, JSON_THROW_ON_ERROR));
        $this->denied($token, 7);
    }

    public function testFailedReviewCannotBecomeAnApplyRequest(): void
    {
        $plan = self::PLAN;
        $plan['rows'][] = ['id' => 15, 'date' => null, 'issue' => 'capacity'];
        self::assertSame('', $this->plans->remember($plan, 7));
        self::assertSame('', $this->plans->remember(self::PLAN, 0));
        self::assertSame([], $this->session->pending);
        $this->denied([], 7);
    }

    public function testOnlyFiveRecentCompletePreviewsAreRetained(): void
    {
        $first = $this->plans->remember(self::PLAN, 7);
        for ($i = 0; $i < 5; $i++) {
            $token = $this->plans->remember(self::PLAN, 7);
        }
        self::assertCount(5, $this->session->pending);
        $this->denied($first, 7);
        $this->session->pending[$token]['expires'] = time();
        $this->denied($token, 7);
    }

    private function denied(mixed $token, int $admin): void
    {
        try {
            $this->plans->consume($token, $admin);
            self::fail('Expected the preview to be unavailable.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('expired', $error->getMessage());
        }
    }
}
