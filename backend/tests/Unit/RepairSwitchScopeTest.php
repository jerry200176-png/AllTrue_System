<?php

namespace Tests\Unit;

use LogicException;
use PHPUnit\Framework\TestCase;
use Tests\Support\WithRepairSwitch;

class RepairSwitchScopeTest extends TestCase
{
    use WithRepairSwitch;

    private const KEY = 'ALLOW_PROD_REPAIR';

    private function repairSwitchState(): array
    {
        $key = self::KEY;

        return [
            getenv($key),
            array_intersect_key($_ENV, [$key => true]),
            array_intersect_key($_SERVER, [$key => true]),
        ];
    }

    public function test_enabled_call_returns_its_result_and_restores_the_absent_flag(): void
    {
        $before = $this->repairSwitchState();
        $this->withRepairSwitch(false, function (): void {
            $this->assertSame([false, [], []], $this->repairSwitchState());
            $result = $this->withRepairSwitch(true, function (): int {
                $on = [self::KEY => '1'];
                $this->assertSame(['1', $on, $on], $this->repairSwitchState());

                return 7;
            });
            $this->assertSame(7, $result);
            $this->assertSame([false, [], []], $this->repairSwitchState());
        });
        $this->assertTrue($before === $this->repairSwitchState());
    }

    public function test_denial_fixture_restores_each_channel_after_an_exception(): void
    {
        $before = $this->repairSwitchState();
        $this->withRepairSwitch(true, function (): void {
            $_ENV[self::KEY] = '0';
            unset($_SERVER[self::KEY]);
            $expected = ['1', [self::KEY => '0'], []];
            try {
                $this->withRepairSwitch(false, function (): void {
                    $this->assertSame([false, [], []], $this->repairSwitchState());
                    throw new LogicException('synthetic failure');
                });
                $this->fail('The callback exception must propagate.');
            } catch (LogicException $error) {
                $this->assertSame('synthetic failure', $error->getMessage());
            }
            $this->assertSame($expected, $this->repairSwitchState());
        });
        $this->assertTrue($before === $this->repairSwitchState());
    }
}
