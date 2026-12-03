#!/usr/bin/env python3
"""Offline owner-only Elementor scope and save policy; no WordPress or network required."""
import re
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
THEME = ROOT / "wp-content/themes/hello-elementor-child"
MODULE = THEME / "inc/cas-content-elementor-blog.php"
BLOG = MODULE.read_text(encoding="utf-8")
ROLE = (THEME / "inc/cas-content-role.php").read_text(encoding="utf-8")


class BlogExceptionContract(unittest.TestCase):
    def test_loader_and_native_guards_stay_intact(self):
        loader = (THEME / "inc/cas-content-editor.php").read_text(encoding="utf-8")
        self.assertEqual(loader.count("'cas-content-elementor-blog'"), 1)
        self.assertIn("defined( 'REST_REQUEST' ) && REST_REQUEST", ROLE)
        self.assertIn("return $is_rest ||", ROLE)
        self.assertIn("'wp_ajax_elementor_ajax'", BLOG)
        for forbidden in ["add_cap(", "add_role(", "wp_verify_nonce(", "map_meta_cap", "wp_update_post("]:
            self.assertNotIn(forbidden, BLOG)

    def test_action_allowlist_stays_exact(self):
        allow = BLOG.split("const CAS_ELEMENTOR_BLOG_ALLOWED_ACTIONS = array(", 1)[1].split(");", 1)[0]
        self.assertEqual(dict(re.findall(r"'([a-z_]+)'\s*=>\s*('.*?'|null)", allow)), {
            "get_document_config": "'data.id'",
            "save_builder": "'editor_post_id'",
            "discard_changes": "'editor_post_id'",
            "render_widget": "'editor_post_id'",
            "get_revisions": "'editor_post_id'",
            "get_widgets_config": "'editor_post_id'",
            "dismissed_editor_notices": "null",
            "introduction_viewed": "null",
        })

    def test_ui_targets_only_verified_controls(self):
        css = (THEME / "css/cas-content-elementor-blog.css").read_text(encoding="utf-8")
        rules = re.sub(r"/\*.*?\*/", "", css, flags=re.S).strip()
        selectors, declarations = rules.split("{", 1)
        self.assertEqual({s.strip() for s in selectors.split(",")}, {
            "button.elementor-add-template-button",
            '#elementor-panel-elements-navigation button[data-tab="global"]',
            ".elementor-panel-menu-item-design_system",
        })
        self.assertEqual(declarations.strip(), "display: none !important;\n}")
        for hook in ["elementor/editor/after_enqueue_styles", "elementor/preview/enqueue_styles",
                     "elementor/editor/after_enqueue_scripts", "page_row_actions", "post_row_actions",
                     "enqueue_block_editor_assets", "elementor/frontend/admin_bar/settings"]:
            self.assertIn(f"'{hook}'", BLOG)
        self.assertIn('id:"open-design-system-toolbar",priority:4,overwrite:true,props:{visible:false}', BLOG)
        self.assertNotIn("show_navigator", BLOG)
        self.assertNotIn("allow_adding_widgets", BLOG)
        self.assertNotIn("can_publish", BLOG)

    @unittest.skipUnless(shutil.which("php"), "PHP CLI is required for the isolated policy check")
    def test_synthetic_policy_matrix(self):
        result = subprocess.run(["php", "-r", PHP_POLICY, str(MODULE)], check=False, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("Policy matrix passed", result.stdout)


PHP_POLICY = r'''
define( 'ABSPATH', '/' );
define( 'CAS_CONTENT_ROLE', 'cas_content' );
function add_action( $hook, $callback, ...$args ) { $GLOBALS['hooks'][$hook][] = $callback; }
function add_filter( $hook, $callback, ...$args ) { $GLOBALS['hooks'][$hook][] = $callback; }
function doing_action( $name ) { return $name === ($GLOBALS['current_action'] ?? null); }
function cas_content_request_targets_closed_type() { return ! cas_elementor_blog_allows_request(); }
function cas_content_is_owner( $id ) {
    $user = get_userdata( $id );
    return $user && 'cas_owner' === $user->user_login && [ CAS_CONTENT_ROLE ] === $user->roles;
}
function get_current_user_id() { return $GLOBALS['actor']; }
function get_userdata( $id ) { return $GLOBALS['users'][$id] ?? false; }
function get_post( $id ) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_status( $id ) { return get_post( $id )->post_status ?? false; }
function user_can( $id, $cap, $post_id ) {
    return ( 'edit_post' === $cap && get_post( $post_id )->post_author === $id ) || ( 'publish_post' === $cap && $GLOBALS['publish'] && $post_id === 5 );
}
function current_user_can( $cap, $id ) {
    if ( 'edit_post' === $cap ) {
        return user_can( get_current_user_id(), $cap, $id );
    }
    return 'publish_post' === $cap && $GLOBALS['publish'] && $id === 5;
}
function sanitize_key( $s ) { return $s; }
function wp_unslash( $s ) { return $s; }
function absint( $i ) { return abs( (int) $i ); }
function check( $expected, $actual, $label ) {
    if ( $expected !== $actual ) { fwrite( STDERR, "$label: expected " . var_export( $expected, true ) . "\n" ); exit(1); }
}
function entry( $id ) {
    $_REQUEST = ['action' => 'elementor', 'post' => $id];
    return cas_elementor_blog_allows_request();
}
function batch( $id, ...$actions ) {
    $_REQUEST = ['action' => 'elementor_ajax', 'editor_post_id' => $id, 'actions' => json_encode( $actions )];
    return cas_elementor_blog_allows_request();
}
function save( $status, $setting ) {
    return ['action' => 'save_builder', 'data' => ['status' => $status, 'settings' => ['post_status' => $setting]]];
}
require $argv[1];
$actor = 2;
$publish = true;
$users = [2 => (object) ['user_login' => 'cas_owner', 'roles' => ['cas_content']],
          3 => (object) ['user_login' => 'other', 'roles' => ['cas_content']]];
foreach ([5 => ['post', 'draft', 2], 6 => ['post', 'publish', 2], 7 => ['post', 'publish', 3],
          8 => ['page', 'draft', 2], 9 => ['post', 'private', 2]] as $id => [$type, $status, $author]) {
    $posts[$id] = (object) ['ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_author' => $author];
}
foreach ([5 => true, 6 => true, 7 => false, 8 => false, 9 => false, 0 => false] as $id => $allowed) {
    check($allowed, entry($id), "entry $id");
    check($allowed, cas_elementor_blog_editor_ui_allowed($id), "UI $id");
}
check(false, entry(['5']), 'malformed ID');
check(true, batch(5, save('draft', 'draft')), 'save draft');
$dispatch_guard = $hooks['wp_ajax_elementor_ajax'][0];
$dispatch_guard();
check(['cas_elementor_blog_guard_widget_usage'], $hooks['update_post_metadata'], 'valid owner save installs the exact filter');
$usage_key = '_elementor_global_widget_included_posts';
check(null, cas_elementor_blog_guard_widget_usage(null, 7, $usage_key), 'unrelated hook leaves check alone');
$current_action = 'elementor/editor/after_save';
check(false, cas_elementor_blog_guard_widget_usage(null, 7, $usage_key), 'preserve metadata on an object the actor cannot edit');
check(null, cas_elementor_blog_guard_widget_usage(null, 5, $usage_key), 'an authorized target still uses native behavior');
check(null, cas_elementor_blog_guard_widget_usage(null, 7, '_elementor_data'), 'no effect on other keys');
check(false, cas_elementor_blog_guard_widget_usage(false, 5, $usage_key), 'do not override existing denials');
$actor = 3;
unset($hooks['update_post_metadata']);
$dispatch_guard();
check(false, isset($hooks['update_post_metadata']), 'unrelated actor never installs the usage filter');
$actor = 2;
unset($current_action);
check(true, batch(5, save('publish', 'publish')), 'native publish');
$publish = false;
check(false, batch(5, save('publish', 'publish')), 'publish requires native authority');
check(true, batch(6, save('publish', 'publish')), 'update already-published post uses edit permission');
$publish = true;
check(true, batch(5, save('autosave', 'autosave')), 'draft autosave');
check(true, batch(6, save('autosave', 'autosave')), 'published autosave remains subject to native revision checks');
check(false, batch(6, save('draft', 'draft')), 'no unpublish');
check(false, batch(5, save('pending', 'pending')), 'no pending');
check(false, batch(5, save('autosave', 'publish')), 'status fields must match');
check(false, batch(5, ['action' => 'save_builder']), 'status fields required');
check(false, batch(5, save('publish', 'publish'), save('draft', 'draft')), 'one save per batch');
check(false, batch(7, save('publish', 'publish')), 'not an editable post');
check(false, batch(5, ['action' => 'get_document_config', 'data' => ['id' => 6]]), 'document target must match');
check(false, batch(5, ['action' => 'render_widget', 'data' => ['editor_post_id' => 6]]), 'editor target must match');
check(false, batch(5, ['action' => 'get_library_data'], save('draft', 'draft')), 'unknown action denies the batch');
$actions = ['edit_with_elementor' => 'link', 'edit' => 'native'];
check($actions, cas_elementor_blog_row_actions($actions, $posts[6]), 'owner keeps blog edit link');
check(['edit' => 'native'], cas_elementor_blog_row_actions($actions, $posts[8]), 'owner non-blog entry hidden');
$actor = 3;
check(false, entry(7), 'another restricted account has no exception');
check($actions, cas_elementor_blog_row_actions($actions, $posts[8]), 'other accounts are unaffected by UI');
$actor = 2;
$users[2]->roles[] = 'administrator';
check(false, entry(5), 'administrator not matched');
check(false, cas_elementor_blog_editor_ui_allowed(5), 'administrator UI unchanged');
echo "Policy matrix passed\n";
'''


if __name__ == "__main__":
    unittest.main()
