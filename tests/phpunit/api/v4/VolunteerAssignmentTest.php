<?php

use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;

/**
 * Tests that the APIv4 VolunteerAssignment entity only forwards declared fields
 * to APIv3 Activity.create (which has no permission checks and supports
 * "api.*" chaining).
 *
 * @group headless
 */
class api_v4_VolunteerAssignmentTest extends \PHPUnit\Framework\TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {

  private $needId;

  private $actingContactId;

  public function setUpHeadless() {
    return \Civi\Test::headless()->installMe(__DIR__)->apply();
  }

  public function setUp(): void {
    parent::setUp();
    $this->actingContactId = (int) civicrm_api3('Contact', 'create', [
      'contact_type' => 'Individual',
      'first_name' => 'Logged',
      'last_name' => 'In',
    ])['id'];
    \CRM_Core_Session::singleton()->set('userID', $this->actingContactId);
    $project = civicrm_api4('VolunteerProject', 'create', [
      'checkPermissions' => FALSE,
      'values' => ['title' => 'Test project', 'entity_table' => 'civicrm_event', 'entity_id' => 1, 'is_active' => TRUE],
    ])->first();
    $this->needId = civicrm_api4('VolunteerNeed', 'create', [
      'checkPermissions' => FALSE,
      'values' => [
        'project_id' => $project['id'],
        'is_active' => TRUE,
        'is_flexible' => FALSE,
        'start_time' => '2030-01-10 10:00:00',
        'duration' => 60,
        'visibility_id' => 1,
        'quantity' => 5,
      ],
    ])->first()['id'];
  }

  private function create(array $extra = []) {
    return civicrm_api4('VolunteerAssignment', 'create', [
      'checkPermissions' => FALSE,
      'values' => [
        'volunteer_need_id' => $this->needId,
        'assignee_contact_id' => $this->actingContactId,
      ] + $extra,
    ])->first();
  }

  public function testCreateAndUpdate() {
    $row = $this->create(['subject' => 'one']);
    $this->assertNotEmpty($row['id']);
    civicrm_api4('VolunteerAssignment', 'update', [
      'checkPermissions' => FALSE,
      'where' => [['id', '=', $row['id']]],
      'values' => ['subject' => 'two'],
    ]);
    $this->assertEquals('two', civicrm_api3('Activity', 'getvalue', ['id' => $row['id'], 'return' => 'subject']));
  }

  public function testChainingKeysRejected() {
    $before = civicrm_api3('Contact', 'getcount', []);
    foreach (['api.Contact.create' => ['contact_type' => 'Individual', 'first_name' => 'X'], 'check_permissions' => FALSE] as $key => $value) {
      try {
        $this->create([$key => $value]);
        $this->fail("Key $key should have been rejected");
      }
      catch (\CRM_Core_Exception $e) {
        $this->assertStringContainsString($key, $e->getMessage());
      }
    }
    $this->assertEquals($before, civicrm_api3('Contact', 'getcount', []));
  }

  public function testSourceContactAndTypeNotCallerControlled() {
    $other = civicrm_api3('Contact', 'create', ['contact_type' => 'Individual', 'first_name' => 'Other'])['id'];
    $row = $this->create(['source_contact_id' => $other, 'activity_type_id' => 1]);
    $activity = civicrm_api3('Activity', 'getsingle', ['id' => $row['id'], 'return' => ['source_contact_id', 'activity_type_id']]);
    $this->assertEquals($this->actingContactId, $activity['source_contact_id']);
    $this->assertEquals(CRM_Volunteer_BAO_Assignment::getActivityTypeId(), $activity['activity_type_id']);
  }

  public function testCannotRewriteNonVolunteerActivity() {
    $activity = civicrm_api3('Activity', 'create', [
      'activity_type_id' => 'Meeting',
      'source_contact_id' => $this->actingContactId,
      'subject' => 'unrelated',
    ]);
    try {
      $this->create(['id' => $activity['id'], 'subject' => 'hijacked']);
      $this->fail('Non-volunteer activity id should have been rejected');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertEquals('unrelated', civicrm_api3('Activity', 'getvalue', ['id' => $activity['id'], 'return' => 'subject']));
    }
  }

}
