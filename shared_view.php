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
// (c) 2016 GTN - Global Training Network GmbH <office@gtn-solutions.com>.

use block_exaport\form\collection_pdf_settings;
use block_exaport\local\collection_pdf;
use block_exaport\local\editor_files;
use block_exaport\output\collection_cv;
use block_exaport\view_helper;
use block_exaport\view_layout;
use function block_exaport\common\print_error;

require_once(__DIR__ . '/inc.php');
require_once(__DIR__ . '/lib/item_content_helpers.php');
require_once(__DIR__ . '/blockmediafunc.php');
require_once(__DIR__ . '/locallib.php');

require_login(0, true);

$access = required_param('access', PARAM_TEXT);
$preview = optional_param('pdfpreview', false, PARAM_BOOL);
$download = optional_param('aspdf', false, PARAM_BOOL) || optional_param('ispdf', false, PARAM_BOOL);

$collectionurl = new moodle_url('/blocks/exaport/shared_view.php', ['access' => $access]);
if ($courseid = optional_param('courseid', 0, PARAM_INT)) {
    $collectionurl->param('courseid', $courseid);
}
// Public Category links identify the Collection separately from the share hash.
if ($viewid = optional_param('viewid', 0, PARAM_INT)) {
    $collectionurl->param('viewid', $viewid);
}
$previewurl = new moodle_url($collectionurl, ['pdfpreview' => 1]);
$PAGE->set_url($preview ? $previewurl : $collectionurl);
$context = context_system::instance();
$PAGE->set_context($context);

// All three outputs start with the same live sharing grant.
if (!$view = block_exaport_get_view_from_access($access)) {
    print_error('viewnotfound', 'block_exaport');
}
if (!$user = $DB->get_record('user', ['id' => $view->userid])) {
    print_error('nouserforid', 'block_exaport');
}

$view->layout = view_layout::for_display((int)$view->layout);
$weights = view_layout::column_weights($view->layout);
$collectiontitle = format_string($view->name, true, ['context' => $context]);
$collectiondescription = view_helper::format_description($view, $access);
$pdf = null;
if ($preview || $download) {
    $PAGE->set_cacheable(false);
    $saved = unserialize_array((string)$view->pdf_settings) ?: [];
    $customfont = collection_pdf_settings::has_custom_font($saved);
    $settings = collection_pdf_settings::normalise($saved);
    $form = null;
    if (!$download && (int)$USER->id === (int)$view->userid) {
        $form = new collection_pdf_settings($previewurl, ['customfont' => $customfont]);
        $form->set_data($customfont ? ['fontfamily' => 'keep'] + $settings : $settings);
        if ($data = $form->get_data()) {
            $settings = collection_pdf_settings::for_storage((array)$data, $saved);
            $DB->set_field('block_exaportview', 'pdf_settings', serialize($settings), ['id' => $view->id]);
            redirect($previewurl);
        }
    }
    $pdf = new collection_pdf($settings, $access);
} else {
    block_exaport_init_js_css();
    block_exaport_add_iconpack();
    if ($view->access->request === 'intern') {
        block_exaport_print_header('shared_views');
    } else {
        $PAGE->set_title(get_string('externaccess', 'block_exaport'));
        $PAGE->set_heading(get_string('externaccess', 'block_exaport') . ' ' . s(fullname($user)));
        echo $OUTPUT->header();
        echo block_exaport_wrapperdivstart();
    }
    echo block_exaport_get_view_layout_style_from_settings($view, 'shared_view');
}

// Keep empty columns in their original positions, including when a borrowed Page is no longer shared.
$columns = array_fill(1, count($weights), []);
$blocks = $DB->get_records('block_exaportviewblock', ['viewid' => $view->id], 'positionx, positiony, id');
$blocktypes = array_column($blocks, 'type');
if (in_array('badge', $blocktypes, true)) {
    $badges = array_column(block_exaport_get_all_user_badges($view->userid), null, 'id');
}

$heading = static function(string $title, string $class = 'header') use ($pdf): string {
    if ($title === '') {
        return '';
    }
    // The Collection editor saves escaped block titles, while templates can supply plain text.
    $title = s(htmlspecialchars_decode($title, ENT_QUOTES));
    if ($pdf) {
        return html_writer::tag('h3', $title);
    }
    return html_writer::div(nl2br($title), $class);
};

foreach ($blocks as $block) {
    if (!isset($columns[$block->positionx])) {
        continue;
    }
    if ($block->type === 'item') {
        $item = $DB->get_record('block_exaportitem', ['id' => $block->itemid]);
        if (!$item) {
            $block->type = 'text';
        } else if ((int)$item->userid !== (int)$view->userid
                && !block_exaport_can_user_access_shared_item($view->userid, $item->id)) {
            continue; // Hide unshared items.
        }
    }

    $blockcontent = '';
    if (!in_array($block->type, ['cv_group', 'cv_information'], true) && $block->text !== null && $block->text !== '') {
        $block->text = view_helper::format_editor_text($view, $access, $block->text, 'view_content', $pdf);
    }
    switch ($block->type) {
        case 'item':
            $title = format_string($item->name, true, ['context' => $context]);
            if ($pdf) {
                $blockcontent = html_writer::tag('h3', $title);
            } else {
                $itemurl = new moodle_url('/blocks/exaport/shared_item.php', [
                    'access' => 'view/' . $access,
                    'itemid' => (int)$item->id,
                ]);
                if (str_starts_with($access, 'category/')) {
                    $itemurl->param('viewid', $view->id);
                }
                $link = html_writer::link($itemurl, trim($title) === '' ? block_exaport_get_string('show') : $title);
                $blockcontent = html_writer::div($link, 'view-item-header view-item-link', ['title' => $item->type]);
            }
            $intro = process_media_url($item->intro ?? '', $block->width ?: 320, $block->height ?: 240);
            if (str_contains($intro, '@@PLUGINFILE@@/')) {
                $intro = editor_files::rewrite($intro, context_user::instance($item->userid), 'item_content',
                    'view/' . $access . '/itemid/' . $item->id, str_starts_with($access, 'category/') ? $view->id : 0);
            }
            $intro = format_text($intro, FORMAT_HTML);
            if (trim($intro) !== '') {
                $blockcontent .= $pdf ? $intro : html_writer::div($intro, 'view-item-text');
            }

            // Structured blocks coexist with unrelated parent metadata.
            $structuredblocks = block_exaport_get_item_content_blocks((int)$item->id);
            if ($structuredblocks) {
                $content = new \block_exaport\output\item_content_blocks(
                    $structuredblocks, null, (int)$item->userid, false, false, 'view/' . $access, $pdf
                );
                $data = $content->export_for_template($OUTPUT);
                $blockcontent .= $pdf ? $content->render_for_pdf($OUTPUT, $data)
                    : $OUTPUT->render_from_template('block_exaport/item_content_blocks', ['embedded' => true] + $data);
            }
            if (!$pdf) {
                if ($compbadge = block_exaport_get_item_comp_footer_badge($item)) {
                    $blockcontent .= html_writer::div($compbadge, 'view-item-competences');
                }
                $blockcontent = html_writer::div($blockcontent, 'view-item view-item-type-' . $item->type);
            }
            break;
        case 'personal_information':
            $info = '';
            if (isset($block->picture)) {
                $picture = html_writer::empty_tag('img', ['src' => $block->picture, 'alt' => '']);
                $info .= html_writer::div($picture, 'picture', ['style' => 'float:right; position: relative;']);
            }
            if (isset($block->firstname) || isset($block->lastname)) {
                $name = trim(($block->firstname ?? '') . ' ' . ($block->lastname ?? ''));
                $info .= html_writer::div(s($name), 'name');
            }
            if (isset($block->email)) {
                $info .= html_writer::div(s($block->email), 'email');
            }
            if (isset($block->text)) {
                $text = block_exaport_add_view_access_parameter_to_url($block->text, $access, ['src', 'href']);
                $info .= html_writer::div($text, 'body');
            }
            $blockcontent = $heading($block->block_title ?? '') . html_writer::div($info, 'view-personal-information');
            break;
        case 'headline':
            $blockcontent = $pdf ? html_writer::tag('h2', nl2br($block->text))
                : html_writer::div(nl2br($block->text), 'header view-header');
            break;
        case 'media':
            $blockcontent = $heading($block->block_title ?? '', 'header view-header');
            $blockcontent .= html_writer::div(view_helper::format_media($block), 'view-media');
            break;
        case 'badge':
            if (!isset($badges[$block->itemid])) {
                continue 2; // Badge not found.
            }
            $badge = $badges[$block->itemid];
            $badgecontext = $badge->courseid ? context_course::instance($badge->courseid) : context_system::instance();
            $url = moodle_url::make_pluginfile_url($badgecontext->id, 'badges', 'badgeimage', $badge->id, '/', 'f1');
            $pdf?->add_badge_image($url->out(false), $badgecontext, (int)$badge->id);
            $picture = html_writer::empty_tag('img', ['src' => $url, 'alt' => '']);
            $badgehtml = html_writer::div($picture, 'picture',
                ['style' => 'float:right; position: relative; height: 100px; width: 100px;']);
            $badgehtml .= html_writer::div(format_text($badge->description, FORMAT_HTML), 'badge-description');
            $blockcontent = $heading($badge->name) . html_writer::div($badgehtml, 'view-text');
            break;
        case 'cv_group':
        case 'cv_information':
            $cv ??= new collection_cv($view->userid, $access);
            $body = $cv->render($block);
            if ($body !== '') {
                $blockcontent = html_writer::div($body, 'view-cv-information');
            }
            break;
        default:
            // Text.
            $blockcontent = $heading($block->block_title ?? '');
            if (trim($block->text ?? '') !== '') {
                $blockcontent .= $pdf ? $block->text : html_writer::div($block->text);
            }
            if (!$pdf && $blockcontent !== '') {
                $blockcontent = html_writer::div($blockcontent, 'view-text');
            }
    }
    $columns[$block->positionx][] = $pdf
        ? ['html' => $blockcontent, 'headline' => $block->type === 'headline']
        : $blockcontent;
}

if ($pdf) {
    $document = $pdf->prepare($collectiontitle, $collectiondescription, array_values($columns), $weights, $user);
    if ($download) {
        $pdf->download($collectiontitle, $document);
    }

    $previewtitle = get_string('collection_pdf_preview', 'block_exaport');
    $PAGE->set_title($previewtitle);
    $PAGE->set_heading($previewtitle);
    $PAGE->requires->css('/blocks/exaport/css/shared_view.css');
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('block_exaport/collection_pdf_preview', [
        'collectionurl' => $collectionurl->out(false),
        'downloadurl' => (new moodle_url($collectionurl, ['aspdf' => 1]))->out(false),
        'settingsform' => $form?->render(),
        'customfont' => $customfont,
        'document' => $document,
        'paper' => $pdf->preview_paper(),
    ]);
} else {
    echo $PAGE->get_renderer('block_exaport')->view_content_canvas(
        (int)$view->layout,
        $columns,
        $collectiontitle,
        $collectiondescription,
        $previewurl
    );
    echo block_exaport_wrapperdivend();
}
echo $OUTPUT->footer();
