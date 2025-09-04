<?php
/**
 * Plugin Name: Comment Curate
 * Description: Adds a 'private' status for comments. Private comments are only visible in the admin area and hidden from the frontend. Automatically marks future comments from the same IP or email as private.
 * Version: 1.0
 * Author: MaiSui
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

// 定义新状态为 'private'
define('CC_STATUS', 'private');

class Comment_Curate {

    public function __construct() {
        // 1. 在评论行操作中添加 "设为私密" 链接
        add_filter('comment_row_actions', [$this, 'add_private_action_link'], 10, 2);

        // 2. 处理点击 "设为私密" 链接后的逻辑
        add_action('admin_init', [$this, 'handle_private_comment_action']);

        // 3. 在评论状态过滤器中添加 "私密" 视图
        add_filter('comment_status_links', [$this, 'add_private_status_view']);

        // 4. 修改后台评论查询以响应 "私密" 视图
        add_action('pre_get_comments', [$this, 'filter_comments_by_status_in_admin']);

        // 5. 从前端彻底移除 "私密" 状态的评论
        add_action('pre_get_comments', [$this, 'exclude_private_comments_from_frontend']);

        // 6. 在新评论提交时进行自动审核
        add_filter('preprocess_comment', [$this, 'automatically_set_private_comments']);
    }

    /**
     * 1. 添加 "设为私密" 链接
     */
    public function add_private_action_link($actions, $comment) {
        if ($comment->comment_approved !== CC_STATUS) {
            $private_link = add_query_arg(
                [
                    'action' => 'cc_set_private',
                    'c' => $comment->comment_ID,
                    '_wpnonce' => wp_create_nonce('cc_set_private_nonce_' . $comment->comment_ID)
                ],
                admin_url('comment.php')
            );
            $actions['cc_private'] = '<a href="' . esc_url($private_link) . '" style="color:#a00;">设为私密</a>';
        } else {
            $unprivate_link = add_query_arg(
                [
                    'action' => 'cc_set_pending',
                    'c' => $comment->comment_ID,
                    '_wpnonce' => wp_create_nonce('cc_set_pending_nonce_' . $comment->comment_ID)
                ],
                admin_url('comment.php')
            );
            $actions['cc_unprivate'] = '<a href="' . esc_url($unprivate_link) . '">转为待审</a>';
        }
        return $actions;
    }

    /**
     * 2. 处理 "设为私密" 和 "转为待审" 的动作
     */
    public function handle_private_comment_action() {
        // 处理设为私密
        if (isset($_GET['action']) && $_GET['action'] === 'cc_set_private' && isset($_GET['c'])) {
            $comment_id = intval($_GET['c']);
            check_admin_referer('cc_set_private_nonce_' . $comment_id);

            wp_update_comment(['comment_ID' => $comment_id, 'comment_approved' => CC_STATUS]);
            
            wp_redirect(remove_query_arg(['action', 'c', '_wpnonce'], wp_get_referer()));
            exit;
        }

        // 处理转为待审
        if (isset($_GET['action']) && $_GET['action'] === 'cc_set_pending' && isset($_GET['c'])) {
            $comment_id = intval($_GET['c']);
            check_admin_referer('cc_set_pending_nonce_' . $comment_id);
            
            wp_update_comment(['comment_ID' => $comment_id, 'comment_approved' => 0]); // 0 = pending
            
            wp_redirect(remove_query_arg(['action', 'c', '_wpnonce'], wp_get_referer()));
            exit;
        }
    }

    /**
     * 3. 添加 "私密" 视图链接
     */
    public function add_private_status_view($links) {
        global $wpdb;
        $private_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = %s", CC_STATUS));

        if ($private_count > 0) {
            $links['cc_private'] = "<a href='" . add_query_arg('comment_status', CC_STATUS, admin_url('edit-comments.php')) . "'>私密 <span class='count'>(" . $private_count . ")</span></a>";
        }
        return $links;
    }

    /**
     * 4. 在后台根据状态筛选评论
     */
    public function filter_comments_by_status_in_admin($query) {
        if (is_admin() && isset($_GET['comment_status']) && $_GET['comment_status'] === CC_STATUS) {
            $query->query_vars['status'] = CC_STATUS;
        }
    }

    /**
     * 5. 在前端查询中排除私密的评论
     */
    public function exclude_private_comments_from_frontend($query) {
        if (!is_admin()) {
            // 这个逻辑确保了只有 'approve' 状态的评论能在前台显示，从而自动排除了我们的 'private' 状态。
            // 这是WordPress的默认行为，这里加一道保险。
            if (empty($query->query_vars['status'])) {
                 $query->query_vars['status'] = 'approve';
            }
        }
    }
    
    /**
     * 6. 自动将已标记用户的评论设为私密
     */
    public function automatically_set_private_comments($commentdata) {
        global $wpdb;
        
        // 如果评论已经是 'private' 状态 (可能被其他插件修改), 则不作处理
        if (isset($commentdata['comment_approved']) && $commentdata['comment_approved'] === CC_STATUS) {
            return $commentdata;
        }

        $author_ip = $commentdata['comment_author_IP'];
        $author_email = $commentdata['comment_author_email'];
        
        // 如果IP或Email为空，则不进行检查
        if (empty($author_ip) && empty($author_email)) {
            return $commentdata;
        }

        // 查询数据库中是否已有来自此IP或Email的私密评论
        $sql = $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = %s AND (comment_author_IP = %s OR comment_author_email = %s)",
            CC_STATUS,
            $author_ip,
            $author_email
        );
        
        $is_flagged = $wpdb->get_var($sql);

        // 如果找到了至少一条记录，则将新评论自动设为私密
        if ($is_flagged > 0) {
            $commentdata['comment_approved'] = CC_STATUS;
        }

        return $commentdata;
    }
}

new Comment_Curate();