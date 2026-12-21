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

use block_exaport\privacy\provider;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\writer;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../lib.php');
require_once(__DIR__ . '/fixtures/exaport_test_helpers_trait.php');

/**
 * Privacy handling of files embedded in Page and Collection editors.
 *
 * @package block_exaport
 * @copyright 2026 GTN - Global Training Network GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class privacy_editor_files_test extends \core_privacy\tests\provider_testcase {
    use \block_exaport\tests\exaport_test_helpers_trait;

    public function test_export_rewrites_text_images_and_skips_unreferenced_profile_files(): void {
        global $DB;
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);
        $context = \context_user::instance($owner->id);
        $fs = get_file_storage();
        $file = ['contextid' => $context->id, 'component' => 'block_exaport', 'filepath' => '/nested/'];
        $viewid = $this->create_view($owner);
        $DB->insert_record('block_exaportviewblock', ['viewid' => $viewid, 'type' => 'text',
            'positionx' => 1, 'positiony' => 1, 'text' => '<img src="@@PLUGINFILE@@/nested/view.png" alt="View">']);
        $viewfile = $file + ['filearea' => 'view_content', 'itemid' => $viewid];
        $fs->create_file_from_string($viewfile + ['filename' => 'view.png'], 'Collection image');
        $fs->create_file_from_string($viewfile + ['filename' => 'unused.pdf'], 'Unused profile file');

        $itemid = $DB->insert_record('block_exaportitem', ['userid' => $owner->id, 'courseid' => SITEID,
            'name' => 'Page', 'type' => 'note', 'url' => '', 'attachment' => '', 'timemodified' => time()]);
        $block = block_exaport_create_content_block($itemid, 'text', 'Text', '', [
            'content' => '<img src="@@PLUGINFILE@@/nested/page.png" alt="Page">', 'contentformat' => FORMAT_HTML]);
        $fs->create_file_from_string($file + ['filearea' => 'item_content_text', 'itemid' => $block->id,
            'filename' => 'page.png'], 'Page image');

        $this->export_context_data_for_user($owner->id, $context, 'block_exaport');
        $writer = writer::with_context($context);
        $viewpath = ['Exabis ePortfolio/Views'];
        $view = $writer->get_data($viewpath)->views[0];
        $this->assertStringContainsString('files/nested/view.png', $view->blocks[0]->content);
        $this->assertSame(['nested/view.png'], array_keys($writer->get_files($viewpath)));
        $this->assertSame('Collection image', $writer->get_files($viewpath)['nested/view.png']->get_content());
        $blockpath = ['Exabis ePortfolio/Portolio Artifacts/Artifacts/Content blocks', '_' . $block->id];
        $this->assertStringContainsString('files/nested/page.png', $writer->get_data($blockpath)->content);
        $this->assertSame('Page image', $writer->get_files($blockpath)['nested/page.png']->get_content());
    }

    /** Deletion paths which remove a user's Collections. */
    public static function deletion_methods(): array {
        return [['individual'], ['bulk'], ['api']];
    }

    /** @dataProvider deletion_methods */
    #[DataProvider('deletion_methods')]
    public function test_collection_erasure_only_removes_the_selected_owners_files(string $method): void {
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $course = \context_course::instance($this->getDataGenerator()->create_course()->id);
        $fs = get_file_storage();
        $files = [];
        foreach ([$owner, $other] as $user) {
            $viewid = $this->create_view($user);
            foreach (['view', 'view_content'] as $area) {
                $files[$user->id][] = $fs->create_file_from_string([
                    'contextid' => \context_user::instance($user->id)->id, 'component' => 'block_exaport',
                    'filearea' => $area, 'itemid' => $viewid, 'filepath' => '/', 'filename' => 'photo.png',
                ], 'Image');
            }
        }

        match ($method) {
            'individual' => provider::delete_data_for_user(
                new approved_contextlist($owner, 'block_exaport', [$course->id])),
            'bulk' => provider::delete_data_for_users(new approved_userlist($course, 'block_exaport', [$owner->id])),
            'api' => api::delete_user_data($owner->id),
        };
        foreach ($files as $userid => $images) {
            foreach ($images as $image) {
                $this->assertSame($userid == $other->id, $fs->file_exists_by_hash($image->get_pathnamehash()));
            }
        }
    }
}
