<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Characterization: POST /api/v1/swipe-rfid response envelope for a student (status codes + key sets). */
class StudentSwipeResponseShapeTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_in_duplicate_and_sign_out_envelopes(): void
    {
        $campus = Campus::create([
            'name' => 'ShapeCampus', 'Token' => 'shape-token', 'code' => 'shape', 'Current' => 0,
            'LineNotifyID' => '', 'Client_ID' => '', 'Client_Secret' => '', 'LIFFID' => '', 'LIFF_URL' => '',
            'URL' => '', 'TelegramToken' => 'tg-x', 'TelegramChatID' => '', 'TelegramURL' => '',
            'TeachLIFFID' => '', 'TeachLIFF_URL' => '',
        ]);
        $student = Student::create(['name' => 'ShapeKid', 'CampusID' => $campus->id, 'ClassID' => 1, 'RFID' => 'SH-1', 'enable' => 1,
            'TelegramID' => 'fake-tg-a', 'TelegramID1' => 'fake-tg-b', 'TelegramID2' => 'fake-tg-c',
        ]);
        $swipe = fn () => $this->postJson('/api/v1/swipe-rfid', ['branch_code' => (string) $campus->id, 'rfid' => 'SH-1'], ['Authorization' => 'Bearer shape-token']);

        $this->travelTo(today()->setTime(10, 0));
        $in = $swipe()->assertStatus(201);
        $this->assertSame(['ok', 'type', 'action', 'record', 'student', 'class', 'campus'], array_keys($in->json()));
        $in->assertJson(['ok' => true, 'type' => 'student', 'action' => 'sign_in', 'class' => null]);
        $in->assertJsonPath('record.Memo', 'self_study')->assertJsonPath('student.id', $student->id);

        $this->travel(30)->seconds();
        $dup = $swipe()->assertStatus(200);
        $this->assertSame(['ok', 'type', 'action', 'record', 'student', 'campus'], array_keys($dup->json()));
        $dup->assertJson(['action' => 'duplicate_ignored']);

        $this->travel(2)->minutes();
        $out = $swipe()->assertStatus(200);
        $this->assertSame(['ok', 'type', 'action', 'record', 'student', 'campus'], array_keys($out->json()));
        $out->assertJson(['action' => 'sign_out']);
        $this->assertNotNull($out->json('record.SignOutDT'));
        $this->assertSame(1, \App\Models\StudentSignIn::count());
        foreach ([$in, $dup, $out] as $reply) {
            $this->assertSame(['TelegramToken' => null], $reply->json('campus'));
            $reply->assertJsonStructure(['student' => ['TelegramID', 'TelegramID1', 'TelegramID2']]);
            foreach (['TelegramID', 'TelegramID1', 'TelegramID2'] as $field) {
                $reply->assertJsonPath('student.'.$field, null);
            }
            foreach (['tg-x', 'fake-tg-a', 'fake-tg-b', 'fake-tg-c'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $reply->getContent());
            }
        }
    }

    public function test_failure_while_building_the_response_rolls_the_swipe_back(): void
    {
        $campus = Campus::create([
            'name' => 'RbCampus', 'Token' => 'rb-token', 'code' => 'rb', 'Current' => 0,
            'LineNotifyID' => '', 'Client_ID' => '', 'Client_Secret' => '', 'LIFFID' => '', 'LIFF_URL' => '',
            'URL' => '', 'TelegramToken' => '', 'TelegramChatID' => '', 'TelegramURL' => '',
            'TeachLIFFID' => '', 'TeachLIFF_URL' => '',
        ]);
        $student = Student::create(['name' => 'RbKid', 'CampusID' => $campus->id, 'ClassID' => 1, 'RFID' => 'RB-1', 'enable' => 1]);

        try {
            app(\App\Services\RecordStudentSwipe::class)->handle($student, $campus, now(), function () {
                throw new \RuntimeException('payload failed');
            });
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('payload failed', $e->getMessage());
        }

        $this->assertSame(0, \App\Models\StudentSignIn::count());
    }
}
