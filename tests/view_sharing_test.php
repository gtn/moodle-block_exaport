<?php
// This file is part of Exabis Eportfolio (extension for Moodle)
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace block_exaport;

use block_exaport\local\collection_editor;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/exaport/lib/sharelib.php');
require_once($CFG->dirroot . '/blocks/exaport/tests/fixtures/exaport_test_helpers_trait.php');

/**
 * Tests for category-based view sharing:
 *   - view_helper::get_category_shared_view_ids()
 *   - block_exaport_get_view_from_access() extended for category grants
 *   - view_helper::load_flat_views() with $allowedcategoryids
 *
 * @package    block_exaport
 * @copyright  2024 gtn gmbh
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class view_sharing_test extends \advanced_testcase {

    use \block_exaport\tests\exaport_test_helpers_trait;

    /** @var \stdClass Owner user (view/category creator). */
    private \stdClass $owner;

    /** @var \stdClass Recipient user (requests access). */
    private \stdClass $recipient;

    protected function setUp(): void {
        global $CFG;
        $this->resetAfterTest(true);
        $this->owner     = $this->getDataGenerator()->create_user();
        $this->recipient = $this->getDataGenerator()->create_user();

        // Make sure external access is enabled so the ACL gate does not short-circuit.
        // NOTE: the setting is an INVERTED "disable" flag — block_exaport_externaccess_enabled()
        // returns empty($CFG->block_exaport_disable_externaccess), so 0 means enabled.
        // There is no 'block_exaport_externaccess' setting.
        set_config('block_exaport_disable_externaccess', 0);

        // The 'views' feature needs no config: block_exaport_feature_enabled('views')
        // is hardcoded to return true.

        // Ensure block_exaport lib functions are loaded.
        require_once($CFG->dirroot . '/blocks/exaport/lib.php');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Assign a view to a category via block_exaportviewcate.
     *
     * @param int $viewid
     * @param int $catid
     */
    private function assign_view_to_category(int $viewid, int $catid): void {
        global $DB;
        $DB->insert_record('block_exaportviewcate', (object)[
            'viewid' => $viewid,
            'cateid' => $catid,
        ]);
    }

    /**
     * Share a category directly with a user.
     *
     * @param int $catid
     * @param int $userid
     */
    private function share_category_with_user(int $catid, int $userid): void {
        global $DB;
        $DB->insert_record('block_exaportcatshar', (object)[
            'catid'  => $catid,
            'userid' => $userid,
            'notify' => 0,
        ]);
    }

    /**
     * Share a category with a cohort (groupid column stores cohort ids).
     *
     * @param int $catid
     * @param int $cohortid
     */
    private function share_category_with_cohort(int $catid, int $cohortid): void {
        global $DB;
        $DB->insert_record('block_exaportcatgroupshar', (object)[
            'catid'   => $catid,
            'groupid' => $cohortid,
        ]);
    }

    // =========================================================================
    // Item access through shared views.
    // =========================================================================

    public function test_public_view_only_authorises_items_in_item_blocks(): void {
        global $DB;

        $this->setGuestUser();
        $viewid = $this->create_view($this->owner, 0, 1);
        $view = $DB->get_record('block_exaportview', ['id' => $viewid]);
        $itemid = (int)$DB->insert_record('block_exaportitem', (object)[
            'userid' => $this->owner->id, 'name' => 'Unlisted item', 'type' => 'file',
        ]);
        $access = 'view/hash/' . $this->owner->id . '-' . $view->hash;
        $this->assertFalse(block_exaport_get_item($itemid, $access));

        $DB->insert_record('block_exaportviewblock', (object)[
            'viewid' => $viewid, 'itemid' => $itemid, 'type' => 'text',
        ]);
        $this->assertFalse(block_exaport_get_item($itemid, $access));

        $DB->insert_record('block_exaportviewblock', (object)[
            'viewid' => $viewid, 'itemid' => $itemid, 'type' => 'item',
        ]);
        $this->assertEquals($itemid, block_exaport_get_item($itemid, $access)->id);
        $otheritemid = (int)$DB->insert_record('block_exaportitem', (object)[
            'userid' => $this->owner->id, 'name' => 'Another unlisted item', 'type' => 'file',
        ]);
        $this->assertFalse(block_exaport_get_item($otheritemid, $access));
    }

    public function test_internal_view_share_does_not_grant_other_items_of_the_owner(): void {
        global $DB;

        $this->setUser($this->recipient);
        $viewid = $this->create_view($this->owner);
        $DB->insert_record('block_exaportviewshar', (object)[
            'viewid' => $viewid, 'userid' => $this->recipient->id,
        ]);
        $itemid = (int)$DB->insert_record('block_exaportitem', (object)[
            'userid' => $this->owner->id, 'name' => 'Unlisted item', 'type' => 'file',
        ]);
        $access = 'view/id/' . $this->owner->id . '-' . $viewid;
        $this->assertFalse(block_exaport_get_item($itemid, $access));
        $DB->insert_record('block_exaportviewblock', (object)[
            'viewid' => $viewid, 'itemid' => $itemid, 'type' => 'item',
        ]);
        $this->assertEquals($itemid, block_exaport_get_item($itemid, $access)->id);
    }

    public function test_public_view_can_still_include_an_item_shared_to_its_owner(): void {
        global $DB;

        $this->setGuestUser();
        $originalowner = $this->getDataGenerator()->create_user();
        $itemid = (int)$DB->insert_record('block_exaportitem', (object)[
            'userid' => $originalowner->id, 'name' => 'Reshared item', 'type' => 'file',
        ]);
        $DB->insert_record('block_exaportitemshar', (object)[
            'itemid' => $itemid, 'userid' => $this->owner->id,
        ]);
        $viewid = $this->create_view($this->owner, 0, 1);
        $view = $DB->get_record('block_exaportview', ['id' => $viewid]);
        $DB->insert_record('block_exaportviewblock', (object)[
            'viewid' => $viewid, 'itemid' => $itemid, 'type' => 'item',
        ]);
        $actual = block_exaport_get_item($itemid, 'view/hash/' . $this->owner->id . '-' . $view->hash);
        $this->assertEquals($itemid, $actual->id);
        $this->assertEquals($originalowner->id, $actual->userid);
    }

    // =========================================================================
    // get_category_shared_view_ids() tests
    // =========================================================================

    /**
     * A view assigned to a category shared directly with the recipient is returned.
     */
    public function test_direct_share_returns_view(): void {
        global $USER;
        $USER = $this->recipient;

        $catid  = $this->create_category($this->owner, internshare: 1); // internshare=1
        $viewid = $this->create_view($this->owner);
        $this->assign_view_to_category($viewid, $catid);
        $this->share_category_with_user($catid, $this->recipient->id);

        $ids = view_helper::get_category_shared_view_ids($this->recipient->id);
        $this->assertContains($viewid, $ids);
    }

    /**
     * A view in a descendant of a shared category is returned (recursive inheritance).
     */
    public function test_subcategory_inheritance_is_recursive(): void {
        global $USER;
        $USER = $this->recipient;

        $rootcatid  = $this->create_category($this->owner, internshare: 1);
        $childcatid = $this->create_category($this->owner, pid: $rootcatid, internshare: 1);
        $grandcatid = $this->create_category($this->owner, pid: $childcatid);

        $viewid = $this->create_view($this->owner);
        $this->assign_view_to_category($viewid, $grandcatid);
        $this->share_category_with_user($rootcatid, $this->recipient->id);

        $ids = view_helper::get_category_shared_view_ids($this->recipient->id);
        $this->assertContains($viewid, $ids);
    }

    /**
     * A view in a cohort-shared category is returned when the recipient is a cohort member.
     */
    public function test_cohort_share_returns_view(): void {
        global $USER;
        $USER = $this->recipient;

        $cohort = $this->getDataGenerator()->create_cohort();
        cohort_add_member($cohort->id, $this->recipient->id);

        $catid  = $this->create_category($this->owner, internshare: 1);
        $viewid = $this->create_view($this->owner);
        $this->assign_view_to_category($viewid, $catid);
        $this->share_category_with_cohort($catid, $cohort->id);

        $ids = view_helper::get_category_shared_view_ids($this->recipient->id);
        $this->assertContains($viewid, $ids);
    }

    /**
     * A view in a category NOT shared to the recipient is not returned.
     */
    public function test_unshared_category_view_not_returned(): void {
        global $USER;
        $USER = $this->recipient;

        $catid  = $this->create_category($this->owner, internshare: 1); // internshare but not shared to anyone
        $viewid = $this->create_view($this->owner);
        $this->assign_view_to_category($viewid, $catid);
        // No share record inserted.

        $ids = view_helper::get_category_shared_view_ids($this->recipient->id);
        $this->assertNotContains($viewid, $ids);
    }

    /**
     * Empty result when recipient has no shared categories at all.
     */
    public function test_no_shared_categories_returns_empty(): void {
        global $USER;
        $USER = $this->recipient;

        $ids = view_helper::get_category_shared_view_ids($this->recipient->id);
        $this->assertSame([], $ids);
    }

    /**
     * A view owned by user B placed in user A's shared category must NOT be reachable
     * via A's share (owner scoping).
     */
    public function test_owner_scoping_blocks_cross_owner_view(): void {
        global $USER;
        $USER = $this->recipient;

        // User B (owner) creates and shares a category.
        $catid = $this->create_category($this->owner, internshare: 1);
        $this->share_category_with_user($catid, $this->recipient->id);

        // User C (other) creates a view and assigns it to B's category.
        $other  = $this->getDataGenerator()->create_user();
        $viewid = $this->create_view($other);
        $this->assign_view_to_category($viewid, $catid);

        $ids = view_helper::get_category_shared_view_ids($this->recipient->id);
        $this->assertNotContains($viewid, $ids);
    }

    // =========================================================================
    // block_exaport_get_view_from_access() — id/ branch category grant
    // =========================================================================

    /**
     * A view in a shared category is accessible via block_exaport_get_view_from_access(id/...)
     * even when its own shareall=0 and there is no per-user view share record.
     */
    public function test_get_view_from_access_category_grant(): void {
        global $USER;
        $USER = $this->recipient;

        $catid  = $this->create_category($this->owner, internshare: 1);
        $viewid = $this->create_view($this->owner, 0); // shareall=0, not shared individually
        $this->assign_view_to_category($viewid, $catid);
        $this->share_category_with_user($catid, $this->recipient->id);

        $access = 'id/' . $this->owner->id . '-' . $viewid;
        $view   = block_exaport_get_view_from_access($access);
        $this->assertNotEmpty($view, 'View should be accessible via category grant');
        $this->assertEquals($viewid, (int)$view->id);
    }

    /**
     * A view NOT in a shared category is not accessible to the recipient.
     */
    public function test_get_view_from_access_no_category_grant(): void {
        global $USER;
        $USER = $this->recipient;

        // No category, no share.
        $viewid = $this->create_view($this->owner, 0);

        $access = 'id/' . $this->owner->id . '-' . $viewid;
        $view   = block_exaport_get_view_from_access($access);
        $this->assertEmpty($view, 'View without category grant must not be accessible');
    }

    public function test_text_block_uploads_are_images_even_in_a_shared_draft(): void {
        global $CFG;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $draftid = file_get_unused_draft_itemid();
        $draft = ['contextid' => \context_user::instance($this->owner->id)->id, 'component' => 'user',
            'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/'];
        $fs = get_file_storage();
        $fs->create_file_from_pathname($draft + ['filename' => 'photo.png'], $CFG->dirroot . '/pix/moodlelogo.png');
        $fs->create_file_from_string($draft + ['filename' => 'fake.png'], 'Not an image');
        $profile = $fs->create_file_from_string($draft + ['filename' => 'profile.pdf'], 'Existing profile document');
        // Previously saved in the shared file area, but never linked from a Text block.
        $fs->create_file_from_storedfile(['component' => 'block_exaport', 'filearea' => 'view_content',
            'itemid' => $viewid], $profile);
        $url = \moodle_url::make_draftfile_url($draftid, '/', 'photo.png')->out(false);
        $blocks = [
            ['type' => 'personal_information', 'text' => '<a href="@@PLUGINFILE@@/profile.pdf">Profile</a>'],
            ['type' => 'text', 'text' => '<img src="' . $url . '">'],
        ];
        $this->assertNull(collection_editor::save_content($viewid, $draftid,
            json_encode($blocks, JSON_UNESCAPED_SLASHES)));
        $blocks[1]['text'] = '<img src="' . str_replace('photo.png', 'fake.png', $url) . '">';
        $this->assertSame(get_string('itemeditorimagesonly', 'block_exaport'),
            collection_editor::save_content($viewid, $draftid, json_encode($blocks, JSON_UNESCAPED_SLASHES)));
        $blocks[1]['text'] = $blocks[0]['text'];
        $this->assertSame(get_string('itemeditorimagesonly', 'block_exaport'),
            collection_editor::save_content($viewid, $draftid, json_encode($blocks, JSON_UNESCAPED_SLASHES)));
    }

    public function test_existing_text_block_media_can_be_kept_but_not_replaced_with_another_non_image(): void {
        global $DB;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $contextid = \context_user::instance($this->owner->id)->id;
        $text = '<audio controls><source src="@@PLUGINFILE@@/audio/voice.mp3"></audio>';
        $block = ['viewid' => $viewid, 'type' => 'text', 'text' => $text, 'positionx' => 1, 'positiony' => 1];
        $DB->insert_record('block_exaportviewblock', $block);
        $file = ['contextid' => $contextid, 'filepath' => '/audio/', 'filename' => 'voice.mp3'];
        $fs = get_file_storage();
        $fs->create_file_from_string($file + ['component' => 'block_exaport', 'filearea' => 'view_content',
            'itemid' => $viewid], 'Original');
        $draftid = collection_editor::prepare_content_draft($viewid);
        $block['text'] .= '<p>Edited text</p>';
        $blocks = json_encode([$block]);
        $this->assertNull(collection_editor::save_content($viewid, $draftid, $blocks));
        $fs->get_file($contextid, 'user', 'draft', $draftid, '/audio/', 'voice.mp3')->delete();
        $fs->create_file_from_string($file + ['component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid], 'Changed');
        $this->assertSame(get_string('itemeditorimagesonly', 'block_exaport'),
            collection_editor::save_content($viewid, $draftid, $blocks));
    }

    public function test_title_save_updates_the_same_collection_and_only_assigns_owned_categories(): void {
        global $DB;
        $this->setUser($this->owner);
        $category = $this->create_category($this->owner);
        $other = $this->create_category($this->recipient);
        $view = (object)[
            'id' => null, 'name' => 'First title', 'timemodified' => time(),
            'categoryids' => [$category, $category, $other],
            'description_editor' => ['text' => '<p>Draft</p>', 'format' => FORMAT_HTML, 'itemid' => 0],
        ];
        collection_editor::save_title($view);
        $id = $view->id;
        $categories = $DB->get_fieldset_select('block_exaportviewcate', 'cateid', 'viewid = ?', [$id]);
        $this->assertEquals([$category], $categories);

        $view->name = 'Updated title';
        $view->description_editor['text'] = '<p>Updated</p>';
        $view->categoryids = [];
        collection_editor::save_title($view);
        $saved = $DB->get_record('block_exaportview', ['id' => $id], '*', MUST_EXIST);
        $this->assertEquals($this->owner->id, $saved->userid);
        $this->assertSame('Updated title', $saved->name);
        $this->assertSame('<p>Updated</p>', $saved->description);
        $this->assertFalse($DB->record_exists('block_exaportviewcate', ['viewid' => $id]));
    }

    public function test_collection_save_preserves_backslashes_when_rewriting_pasted_images(): void {
        global $CFG, $DB;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $contextid = \context_user::instance($this->owner->id)->id;
        $sourceid = file_get_unused_draft_itemid();
        $fs = get_file_storage();
        $source = ['contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $sourceid, 'filepath' => '/', 'filename' => 'photo.png'];
        $fs->create_file_from_pathname($source, $CFG->dirroot . '/pix/moodlelogo.png');
        $url = \moodle_url::make_draftfile_url($sourceid, '/', 'photo.png')->out(false);
        $code = '<code>/https?:\/\/example/</code>';
        $blocks = [
            ['type' => 'text', 'positionx' => 1, 'text' => $code . '<img src="' . $url . '">'],
            ['type' => 'personal_information', 'positionx' => 2, 'text' => '<img src="' . $url . '">'],
            ['type' => 'headline', 'positionx' => 1, 'text' => $url],
        ];

        // JSON.stringify leaves slashes unescaped. PHP's json_encode escapes them by default.
        foreach ([JSON_UNESCAPED_SLASHES, 0] as $flags) {
            $draftid = file_get_unused_draft_itemid();
            $this->assertNull(collection_editor::save_content($viewid, $draftid, json_encode($blocks, $flags)));
            $saved = $DB->get_records_menu('block_exaportviewblock', ['viewid' => $viewid], '', 'type, text');
            $this->assertSame($code . '<img src="@@PLUGINFILE@@/photo.png">', $saved['text']);
            $this->assertSame('<img src="@@PLUGINFILE@@/photo.png">', $saved['personal_information']);
            $this->assertSame($url, $saved['headline']);
            $this->assertTrue($fs->file_exists($contextid, 'block_exaport', 'view_content', $viewid, '/', 'photo.png'));
        }
    }

    public function test_invalid_block_data_leaves_existing_content_intact(): void {
        global $DB;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $draftid = collection_editor::prepare_content_draft($viewid);
        $json = json_encode([['type' => 'text', 'text' => 'Keep me']]);
        $this->assertNull(collection_editor::save_content($viewid, $draftid, $json));
        try {
            collection_editor::save_content($viewid, $draftid, '[{"type":"text"},null]');
            $this->fail('Invalid block accepted');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame('Keep me', $DB->get_field('block_exaportviewblock', 'text', ['viewid' => $viewid], MUST_EXIST));
        }
    }

    public function test_text_only_edit_at_quota_does_not_copy_profile_files(): void {
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $contextid = \context_user::instance($this->owner->id)->id;
        $fs = get_file_storage();
        $profile = $fs->create_file_from_string(['contextid' => $contextid, 'component' => 'block_exaport',
            'filearea' => 'personal_information', 'itemid' => $this->owner->id, 'filepath' => '/',
            'filename' => 'private.pdf'], 'Private profile document');
        set_config('block_exaport_userquota', $profile->get_filesize());

        $draftid = collection_editor::prepare_content_draft($viewid);
        $this->assertTrue($fs->is_area_empty($contextid, 'user', 'draft', $draftid));
        $blocks = json_encode([['type' => 'text', 'text' => '<p>Updated</p>']]);
        $this->assertNull(collection_editor::save_content($viewid, $draftid, $blocks));
        $this->assertTrue($fs->is_area_empty($contextid, 'block_exaport', 'view_content', $viewid));
        $this->assertTrue($fs->file_exists_by_hash($profile->get_pathnamehash()));
    }

    public function test_collection_quota_counts_pages_and_only_the_net_change(): void {
        global $CFG, $DB;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $contextid = \context_user::instance($this->owner->id)->id;
        $fs = get_file_storage();
        $file = ['contextid' => $contextid, 'filepath' => '/', 'filename' => 'photo.png'];
        $image = file_get_contents($CFG->dirroot . '/pix/moodlelogo.png');
        $fs->create_file_from_string($file + ['component' => 'block_exaport', 'filearea' => 'item_content_text',
            'itemid' => 1], $image);
        $draftid = file_get_unused_draft_itemid();
        $draft = $file + ['component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid];
        $upload = $fs->create_file_from_string($draft, $image);
        $url = \moodle_url::make_draftfile_url($draftid, '/', 'photo.png')->out(false);
        $blocks = json_encode([['type' => 'text', 'text' => '<img src="' . $url . '">']], JSON_UNESCAPED_SLASHES);
        $error = get_string('userquotalimit', 'error');
        set_config('block_exaport_userquota', 2 * strlen($image) - 1);
        $this->assertSame($error, collection_editor::save_content($viewid, $draftid, $blocks));
        $this->assertTrue($fs->is_area_empty($contextid, 'block_exaport', 'view_content', $viewid));
        $this->assertFalse($DB->record_exists('block_exaportviewblock', ['viewid' => $viewid]));

        set_config('block_exaport_userquota', 2 * strlen($image));
        $this->assertNull(collection_editor::save_content($viewid, $draftid, $blocks));
        $savedid = $DB->get_field('block_exaportviewblock', 'id', ['viewid' => $viewid]);
        $upload->delete();
        $larger = $fs->create_file_from_string($draft, $image . 'extra');
        $this->assertSame($error, collection_editor::save_content($viewid, $draftid, $blocks));
        $this->assertSame($savedid, $DB->get_field('block_exaportviewblock', 'id', ['viewid' => $viewid]));
        $this->assertSame($image, $fs->get_file($contextid, 'block_exaport', 'view_content',
            $viewid, '/', 'photo.png')->get_content());

        set_config('block_exaport_userquota', 1);
        $larger->delete();
        $upload = $fs->create_file_from_string($draft, $image);
        $this->assertNull(collection_editor::save_content($viewid, $draftid, $blocks));
        $upload->delete();
        $this->assertNull(collection_editor::save_content($viewid, $draftid, '[]'));
        $this->assertTrue($fs->is_area_empty($contextid, 'block_exaport', 'view_content', $viewid));
    }

    public function test_description_quota_includes_pasted_files_and_collection_blocks(): void {
        global $CFG;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $contextid = \context_user::instance($this->owner->id)->id;
        $fs = get_file_storage();
        $file = ['contextid' => $contextid, 'filepath' => '/', 'filename' => 'photo.png'];
        $sourceid = file_get_unused_draft_itemid();
        $image = $fs->create_file_from_pathname($file + ['component' => 'user', 'filearea' => 'draft',
            'itemid' => $sourceid], $CFG->dirroot . '/pix/moodlelogo.png');
        $fs->create_file_from_storedfile(['component' => 'block_exaport', 'filearea' => 'view_content',
            'itemid' => $viewid], $image);
        $url = \moodle_url::make_draftfile_url($sourceid, '/', 'photo.png')->out(false);
        $editor = ['itemid' => file_get_unused_draft_itemid(), 'text' => '<img src="' . $url . '">'];
        set_config('block_exaport_userquota', 2 * $image->get_filesize() - 1);
        $this->assertSame(get_string('userquotalimit', 'error'), collection_editor::description_file_error(0, $editor));
        $this->assertSame(get_string('userquotalimit', 'error'), collection_editor::description_file_error($viewid, $editor));

        $fs->create_file_from_storedfile(['component' => 'block_exaport', 'filearea' => 'view',
            'itemid' => $viewid], $image);
        $this->assertNull(collection_editor::description_file_error($viewid, $editor));
        $editor['text'] = '';
        $this->assertNull(collection_editor::description_file_error($viewid, $editor));
        $this->assertTrue($fs->file_exists($contextid, 'user', 'draft', $editor['itemid'], '/', 'photo.png'));
        $this->assertSame(get_string('userquotalimit', 'error'), collection_editor::description_file_error(0, $editor));
        $this->assertFalse($fs->is_area_empty($contextid, 'block_exaport', 'view', $viewid));
    }

    public function test_collection_save_keeps_images_but_only_serves_visible_references(): void {
        global $CFG;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $context = \context_user::instance($this->owner->id);
        $contextid = $context->id;
        $fs = get_file_storage();
        $draftid = file_get_unused_draft_itemid();
        $draft = ['contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid,
            'filepath' => '/nested/', 'filename' => 'shared photo.png'];
        $fs->create_file_from_pathname($draft, $CFG->dirroot . '/pix/moodlelogo.png');
        // Moodle accepts trailing whitespace in an image URL.
        $html = '<img src="@@PLUGINFILE@@/nested/shared%20photo.png ">';
        $args = ['id', $this->owner->id . '-' . $viewid, 'nested', 'shared photo.png'];
        $blocks = [
            ['type' => 'text', 'text' => $html, 'positionx' => 1],
            ['type' => 'personal_information', 'text' => $html, 'positionx' => 3],
        ];
        $this->assertNull(collection_editor::save_content($viewid, $draftid, json_encode($blocks)));
        $this->assertNotFalse(view_helper::editor_file($context, 'view_content', $args));
        unset($blocks[0]);
        $this->assertNull(collection_editor::save_content($viewid, $draftid, json_encode($blocks)));
        $this->assertFalse(view_helper::editor_file($context, 'view_content', $args));
        $this->assertTrue($fs->file_exists($contextid, 'block_exaport', 'view_content',
            $viewid, '/nested/', 'shared photo.png'));
        $blocks[1] = ['type' => 'media', 'text' => '<video poster="@@PLUGINFILE@@/nested/shared%20photo.png"></video>'];
        $this->assertNull(collection_editor::save_content($viewid, $draftid, json_encode($blocks)));
        $this->assertFalse($fs->is_area_empty($contextid, 'block_exaport', 'view_content', $viewid));
        $blocks[1] = ['type' => 'personal_information', 'picture' => '@@PLUGINFILE@@/nested/shared photo.png'];
        $this->assertNull(collection_editor::save_content($viewid, $draftid, json_encode($blocks)));
        $this->assertFalse($fs->is_area_empty($contextid, 'block_exaport', 'view_content', $viewid));
        $blocks[1] = ['type' => 'text', 'text' => '<a href="@@PLUGINFILE@@/nested/shared photo.png#detail">Link</a>'];
        $this->assertNull(collection_editor::save_content($viewid, $draftid, json_encode($blocks)));
        $this->assertFalse($fs->is_area_empty($contextid, 'block_exaport', 'view_content', $viewid));
        $this->assertNull(collection_editor::save_content($viewid, $draftid, '[]'));
        $this->assertFalse(view_helper::editor_file($context, 'view_content', $args));
        $this->assertTrue($fs->file_exists($contextid, 'block_exaport', 'view_content',
            $viewid, '/nested/', 'shared photo.png'));
        view_helper::delete_editor_files($this->owner->id, $viewid);
        $this->assertTrue($fs->is_area_empty($contextid, 'block_exaport', 'view_content', $viewid));
    }

    public function test_content_limit_counts_files_across_the_whole_draft(): void {
        global $CFG;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $draftid = file_get_unused_draft_itemid();
        $draft = ['contextid' => \context_user::instance($this->owner->id)->id, 'component' => 'user',
            'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/nested/'];
        $fs = get_file_storage();
        for ($i = 1; $i <= collection_editor::MAX_CONTENT_FILES; $i++) {
            $fs->create_file_from_string($draft + ['filename' => "file$i.txt"], 'Profile');
        }
        $this->assertNull(collection_editor::save_content($viewid, $draftid, '[]'));
        $extra = $fs->create_file_from_pathname($draft + ['filename' => 'unused.png'],
            $CFG->dirroot . '/pix/moodlelogo.png');
        $this->assertSame(get_string('maxfilesreached', 'moodle', collection_editor::MAX_CONTENT_FILES),
            collection_editor::save_content($viewid, $draftid, '[]'));
        $this->assertTrue($fs->file_exists($draft['contextid'], 'user', 'draft', $draftid, '/nested/', 'unused.png'));
        $extra->delete();
        $this->assertNull(collection_editor::save_content($viewid, $draftid, '[]'));
    }

    public function test_lower_upload_limit_keeps_the_saved_image_and_rejects_replacement(): void {
        global $CFG;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $contextid = \context_user::instance($this->owner->id)->id;
        $fs = get_file_storage();
        $file = ['contextid' => $contextid, 'filepath' => '/', 'filename' => 'photo.png', 'userid' => $this->owner->id];
        $bytes = file_get_contents($CFG->dirroot . '/pix/moodlelogo.png');
        $original = $fs->create_file_from_string($file + ['component' => 'block_exaport', 'filearea' => 'view_content',
            'itemid' => $viewid], $bytes);
        set_config('block_exaport_max_uploadfile_size', 10);
        $draftid = collection_editor::prepare_content_draft($viewid);
        $blocks = json_encode([['type' => 'text', 'text' => '<img src="@@PLUGINFILE@@/photo.png">']],
            JSON_UNESCAPED_SLASHES);
        $this->assertNull(collection_editor::save_content($viewid, $draftid, $blocks));
        $fs->get_file($contextid, 'user', 'draft', $draftid, '/', 'photo.png')->delete();
        $fs->create_file_from_string($file + ['component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid],
            $bytes . 'changed');
        $error = get_string('maxbytesfile', 'error', (object)['file' => 'photo.png', 'size' => display_size(10)]);
        $this->assertSame($error, collection_editor::save_content($viewid, $draftid, $blocks));
        $this->assertSame(get_string('invalidfile', 'error'),
            collection_editor::save_content($viewid, file_get_unused_draft_itemid(), $blocks));
        $this->assertSame($bytes, $fs->get_file_by_hash($original->get_pathnamehash())->get_content());
    }

    public function test_cv_groups_render_only_selected_entries_in_order_and_keep_attachments_optional(): void {
        global $DB;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $resumeid = $DB->insert_record('block_exaportresume', [
            'user_id' => $this->owner->id, 'goalspersonal' => 'My plans', 'skillsacademic' => 'Other section',
        ]);
        $ids = [];
        foreach (['First', 'Second', 'Private'] as $index => $name) {
            $ids[] = $DB->insert_record('block_exaportresume_employ', [
                'resume_id' => $resumeid, 'sorting' => $index, 'startdate' => '2025', 'employer' => $name,
                'jobtitle' => 'R&D', 'positiondescription' => '<b>Research</b><script>bad()</script>',
            ]);
        }
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($this->owner->id)->id, 'component' => 'block_exaport',
            'filearea' => 'resume_employ', 'itemid' => $ids[0], 'filepath' => '/', 'filename' => 'work.pdf',
        ], 'Attachment');
        $cv = new \block_exaport\output\collection_cv($this->owner->id, 'id/' . $this->owner->id . '-' . $viewid);
        $single = (object)['type' => 'cv_information', 'resume_itemtype' => 'employ', 'itemid' => $ids[0]];
        $html = $cv->render($single);
        $this->assertStringContainsString('R&amp;D', $html);
        $this->assertStringContainsString('<b>Research</b>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('work.pdf', $html);
        $group = (object)['viewid' => $viewid, 'type' => 'cv_group', 'resume_itemtype' => 'employ',
            'resume_withfiles' => 1, 'text' => $ids[1] . ',0,' . $ids[0], 'positionx' => 1, 'positiony' => 1];
        $id = $DB->insert_record('block_exaportviewblock', $group);
        $grouphtml = $cv->render($group);
        $this->assertStringContainsString($html, $grouphtml);
        $this->assertStringContainsString('work.pdf', $grouphtml);
        $this->assertMatchesRegularExpression('/Second.*First/s', $grouphtml);
        $this->assertStringNotContainsString('Private', $grouphtml);
        $blocks = block_exaport_get_view_blocks((object)['id' => $viewid, 'userid' => $this->owner->id]);
        $this->assertSame($grouphtml, $blocks[$id]->cvhtml);

        $group->resume_itemtype = 'goals';
        $group->text = 'goalspersonal,skillsacademic,user_id';
        $this->assertSame('My plans', $cv->render($group));
    }

    public function test_editor_preserves_revoked_page_position_without_its_contents(): void {
        global $DB;
        $this->setUser($this->owner);
        $viewid = $this->create_view($this->owner);
        $itemid = $DB->insert_record('block_exaportitem', [
            'userid' => $this->recipient->id, 'name' => 'Private title', 'intro' => 'Private body', 'type' => 'note',
        ]);
        $id = $DB->insert_record('block_exaportviewblock', [
            'type' => 'item', 'viewid' => $viewid, 'positionx' => 1, 'positiony' => 1, 'itemid' => $itemid,
        ]);
        $blocks = block_exaport_get_view_blocks((object)['id' => $viewid, 'userid' => $this->owner->id]);
        $this->assertSame(1, $blocks[$id]->unshared);
        $this->assertEquals($itemid, $blocks[$id]->itemid);
        $this->assertStringNotContainsString('Private', json_encode($blocks));
    }

    public function test_media_frame_keeps_only_the_source_and_sizing(): void {
        $block = (object)['contentmedia' => '<iframe src="https://player.vimeo.com/video/1" onload="bad()"></iframe>',
            'width' => 360, 'height' => 240, 'block_title' => 'Presentation'];
        $html = view_helper::format_media($block);
        $this->assertStringContainsString('src="https://player.vimeo.com/video/1"', $html);
        $this->assertStringNotContainsString('onload', $html);
        $block->contentmedia = '<iframe src="javascript:bad()"></iframe>';
        $this->assertSame('', view_helper::format_media($block));
    }

    public function test_view_url_rewrite_skips_unsaved_collection(): void {
        global $CFG, $DB;

        $this->setUser($this->owner);
        $content = '<img src="' . $CFG->wwwroot . '/pluginfile.php/123/block_exaport/resume_editor_cover/1/cover.png">';
        $reads = $DB->perf_get_reads();
        $this->assertSame($content, block_exaport_add_view_access_parameter_to_url($content, (object)['id' => null]));
        $this->assertSame($content, block_exaport_add_view_access_parameter_to_url($content, new \stdClass()));
        $this->assertSame($reads, $DB->perf_get_reads());
    }

    public function test_view_url_rewrite_validates_saved_collection_access(): void {
        global $CFG;
        $viewid = $this->create_view($this->owner);
        $access = 'id/' . $this->owner->id . '-' . $viewid;
        $url = $CFG->wwwroot . '/pluginfile.php/123/block_exaport/resume_editor_cover/1/cover.png';
        $content = '<img src="' . $url . '">';

        $this->setUser($this->owner);
        $this->assertSame(
            '<img src="' . $url . '?access=' . rawurlencode($access) . '">',
            block_exaport_add_view_access_parameter_to_url($content, (object)['id' => $viewid])
        );

        $this->setUser($this->recipient);
        $this->assertSame($content, block_exaport_add_view_access_parameter_to_url($content, $access));
    }

    public function test_only_local_cv_files_receive_collection_access(): void {
        global $CFG;
        $this->setUser($this->owner);
        $access = 'id/' . $this->owner->id . '-' . $this->create_view($this->owner);
        $CFG->wwwroot = 'https://example.invalid:8443/moodle';
        $base = $CFG->wwwroot . '/pluginfile.php';
        $path = '/123/block_exaport/resume_editor_cover/1/cover.png';
        $link = $base . '?file=' . rawurlencode($path) . '&amp;forcedownload=1';
        $html = '<a href="' . $link . '#page">CV</a>';
        $this->assertSame('<a href="' . $link . '&amp;access=' . rawurlencode($access) . '#page">CV</a>',
            block_exaport_add_view_access_parameter_to_url($html, $access, ['src', 'href']));

        $unchanged = '<img src="https://other.invalid/pluginfile.php' . $path . '">' .
            '<a href="https://example.invalid/moodle/pluginfile.php' . $path . '">Different port</a>' .
            '<a href="' . $base . '/123/block_exaport/view_content/' . $access . '/notes.pdf#page">Notes</a>' .
            '<img src="' . $base . $path . '?access=existing">' .
            '<img src="' . $base . $path . '?preview[][]=1">' .
            '<span data-src="' . $base . $path . '">Text</span>';
        $this->assertSame($unchanged,
            block_exaport_add_view_access_parameter_to_url($unchanged, $access, ['src', 'href']));
    }

    public function test_cv_editing_access_is_only_added_for_the_owner(): void {
        global $CFG, $DB;
        $id = $DB->insert_record('block_exaportresume', ['user_id' => $this->owner->id]);
        $access = 'resume/' . $id . '/' . $this->owner->id;
        $url = $CFG->wwwroot . '/pluginfile.php/123/block_exaport/resume_editor_cover/' . $id . '/cover.png';
        $content = '<img src="' . $url . '">';
        $this->setUser($this->owner);
        $this->assertSame('<img src="' . $url . '?access=' . rawurlencode($access) . '">',
            block_exaport_add_view_access_parameter_to_url($content, $access));
        $this->setUser($this->recipient);
        $this->assertSame($content, block_exaport_add_view_access_parameter_to_url($content, $access));
    }

    /**
     * A direct user share remains valid when the view also uses cohort sharing mode.
     */
    public function test_get_view_from_access_direct_grant_with_cohort_mode(): void {
        global $DB, $USER;
        $USER = $this->recipient;

        $viewid = $this->create_view($this->owner, 2);
        $DB->insert_record('block_exaportviewshar', (object)[
            'viewid' => $viewid,
            'userid' => $this->recipient->id,
            'notify' => 0,
        ]);

        $access = 'id/' . $this->owner->id . '-' . $viewid;
        $view = block_exaport_get_view_from_access($access);

        $this->assertNotEmpty($view);
        $this->assertEquals($viewid, (int)$view->id);
    }

    /**
     * Disabling share-all also revokes internal access through an existing URL.
     */
    public function test_get_view_from_access_shareall_disabled(): void {
        global $USER;
        $USER = $this->recipient;
        set_config('block_exaport_disable_shareall', 1);

        $viewid = $this->create_view($this->owner, 1);
        $access = 'id/' . $this->owner->id . '-' . $viewid;

        $this->assertEmpty(block_exaport_get_view_from_access($access));
    }

    /**
     * A view in a descendant of a shared category is accessible (recursive inheritance).
     */
    public function test_get_view_from_access_descendant_category(): void {
        global $USER;
        $USER = $this->recipient;

        $rootcatid  = $this->create_category($this->owner, internshare: 1);
        $childcatid = $this->create_category($this->owner, pid: $rootcatid);

        $viewid = $this->create_view($this->owner, 0);
        $this->assign_view_to_category($viewid, $childcatid);
        $this->share_category_with_user($rootcatid, $this->recipient->id);

        $access = 'id/' . $this->owner->id . '-' . $viewid;
        $view   = block_exaport_get_view_from_access($access);
        $this->assertNotEmpty($view);
        $this->assertEquals($viewid, (int)$view->id);
    }

    // =========================================================================
    // block_exaport_get_view_from_access() — category/ branch (external)
    // =========================================================================

    /**
     * A view in an externally-shared category is accessible via the category hash.
     */
    public function test_get_view_from_access_external_category_hash(): void {
        $hash   = 'ab12cd34';
        $catid  = $this->create_category($this->owner, externaccess: 1, hash: $hash);
        $viewid = $this->create_view($this->owner, 0, 0); // externaccess=0 should not veto
        $this->assign_view_to_category($viewid, $catid);

        // Simulate GET param viewid.
        $_GET['viewid'] = $viewid;

        $access = 'category/hash/' . $this->owner->id . '-' . $hash;
        $view   = block_exaport_get_view_from_access($access);
        $this->assertNotEmpty($view, 'View should be accessible via external category hash');
        $this->assertEquals($viewid, (int)$view->id);
        $this->assertEquals('extern', $view->access->request);

        unset($_GET['viewid']);
    }

    /**
     * A view in a sibling category (outside the shared subtree) is not accessible via the hash.
     */
    public function test_get_view_from_access_external_sibling_category_blocked(): void {
        $hash   = 'ef56gh78';
        // Shared category.
        $catid  = $this->create_category($this->owner, externaccess: 1, hash: $hash);
        // Sibling (private) category.
        $siblingcatid = $this->create_category($this->owner);

        $viewid = $this->create_view($this->owner, 0, 0);
        $this->assign_view_to_category($viewid, $siblingcatid); // NOT in the shared subtree

        $_GET['viewid'] = $viewid;
        $access = 'category/hash/' . $this->owner->id . '-' . $hash;
        $view   = block_exaport_get_view_from_access($access);
        $this->assertEmpty($view, 'View outside shared subtree must not be accessible');
        unset($_GET['viewid']);
    }

    /**
     * External access fails when block_exaport_externaccess_enabled() is false.
     *
     * The setting is an INVERTED "disable" flag: block_exaport_externaccess_enabled()
     * returns empty($CFG->block_exaport_disable_externaccess), so 1 means DISABLED.
     * block_exaport_get_category_from_access() checks this centrally, so the
     * category never resolves and the category/ branch bails out.
     */
    public function test_get_view_from_access_external_disabled(): void {
        set_config('block_exaport_disable_externaccess', 1);

        $hash   = 'ij90kl12';
        $catid  = $this->create_category($this->owner, externaccess: 1, hash: $hash);
        $viewid = $this->create_view($this->owner, 0, 0);
        $this->assign_view_to_category($viewid, $catid);

        $_GET['viewid'] = $viewid;
        $access = 'category/hash/' . $this->owner->id . '-' . $hash;
        $view   = block_exaport_get_view_from_access($access);
        $this->assertEmpty($view, 'External access must fail when externaccess is disabled');
        unset($_GET['viewid']);

        set_config('block_exaport_disable_externaccess', 0);
    }

    /**
     * A view belonging to a different owner is not accessible via the category hash.
     */
    public function test_get_view_from_access_external_wrong_owner_blocked(): void {
        $hash   = 'mn34op56';
        $catid  = $this->create_category($this->owner, externaccess: 1, hash: $hash);

        $other  = $this->getDataGenerator()->create_user();
        $viewid = $this->create_view($other, 0, 0); // Wrong owner
        $this->assign_view_to_category($viewid, $catid);

        $_GET['viewid'] = $viewid;
        $access = 'category/hash/' . $this->owner->id . '-' . $hash;
        $view   = block_exaport_get_view_from_access($access);
        $this->assertEmpty($view, 'View with wrong owner must not be accessible');
        unset($_GET['viewid']);
    }

    // =========================================================================
    // view_helper::load_flat_views() with $allowedcategoryids
    // =========================================================================

    /**
     * load_flat_views() drops views with no intersecting allowed category.
     */
    public function test_load_flat_views_drops_disallowed(): void {
        $sharedcat   = $this->create_category($this->owner, internshare: 1);
        $privatecat  = $this->create_category($this->owner);

        $sharedview  = $this->create_view($this->owner);
        $privateview = $this->create_view($this->owner);
        $this->assign_view_to_category($sharedview, $sharedcat);
        $this->assign_view_to_category($privateview, $privatecat);

        $categories = \block_exaport\category_helper::load_owner_categories($this->owner->id);
        $views = view_helper::load_flat_views($this->owner->id, $categories, 'name', 'asc', [$sharedcat]);

        $viewids = array_keys($views);
        $this->assertContains($sharedview, $viewids);
        $this->assertNotContains($privateview, $viewids);
    }

    /**
     * A view assigned to both a shared and a private category surfaces, and its
     * flatcategories contain only the shared one.
     */
    public function test_load_flat_views_category_badges_restricted(): void {
        $sharedcat  = $this->create_category($this->owner, internshare: 1);
        $privatecat = $this->create_category($this->owner);

        $viewid = $this->create_view($this->owner);
        $this->assign_view_to_category($viewid, $sharedcat);
        $this->assign_view_to_category($viewid, $privatecat);

        $categories = \block_exaport\category_helper::load_owner_categories($this->owner->id);
        $views = view_helper::load_flat_views($this->owner->id, $categories, 'name', 'asc', [$sharedcat]);

        $this->assertArrayHasKey($viewid, $views);
        $view = $views[$viewid];
        $catids = array_map(fn($c) => (int)$c->id, $view->flatcategories);
        $this->assertContains($sharedcat, $catids, 'Shared category badge must be present');
        $this->assertNotContains($privatecat, $catids, 'Private category badge must be absent');
    }
}
