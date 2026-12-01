<?php

class openai_tags_review_page
{
    public function load_module($directory, $urltoroot)
    {
        // No setup needed here for now
    }

    public function match_request($request)
    {
        return $request === 'tag-review';
    }

    function suggest_requests()
        {
                return array(
                        array(
                                'title' => 'Tag Review',
                                'request' => 'tag-review',
                                'nav' => 'footer',
                        ),
                );
    }

    public function process_request($request)
    {
        if (qa_get_logged_in_level() < QA_USER_LEVEL_ADMIN) {
            return array(
                'title' => 'Access Denied',
                'error' => 'You must be an admin to view this page.',
            );
        }

        $content = qa_content_prepare();
        $content['title'] = 'Pending Tag Suggestions';

        // Fetch pending suggestions
        $results = qa_db_read_all_assoc(qa_db_query_sub(
            'SELECT a.id,a.suggested_tags,b.title,b.tags,a.postid FROM ^tag_suggestions a,^posts b WHERE a.postid=b.postid and a.status IS NULL ORDER BY a.created DESC LIMIT 50'
        ));

        $html = '<style>
.tr-table{width:100%;border-collapse:collapse;font-size:14px;color:var(--tr-text)}
.tr-table th,.tr-table td{padding:8px 10px;border-bottom:1px solid var(--tr-border);text-align:left;vertical-align:top}
.tr-table th{background:var(--tr-head);font-weight:600}
.tr-table tr:hover td{background:var(--tr-hover)}
.tr-table a{color:var(--tr-link)}
.tr-table input[type=text]{width:100%;min-width:200px;box-sizing:border-box;padding:5px 8px;border:1px solid var(--tr-border);border-radius:4px;background:var(--tr-input);color:var(--tr-text);margin-bottom:6px}
.tr-btn{padding:4px 12px;border-radius:4px;border:1px solid;cursor:pointer;font-size:13px;margin-right:4px}
.tr-ok{background:#28a745;border-color:#28a745;color:#fff}
.tr-no{background:transparent;border-color:#dc3545;color:#dc3545}
.tr-table{--tr-text:#212121;--tr-border:#e0e0e0;--tr-head:#f5f5f5;--tr-hover:#fafafa;--tr-link:#1565c0;--tr-input:#fff}
html[data-theme="dark"] .tr-table{--tr-text:#e0e0e0;--tr-border:#444;--tr-head:#2a2a2a;--tr-hover:#252525;--tr-link:#64b5f6;--tr-input:#1e1e1e}
</style>';
        $html .= '<table class="tr-table">';
        $html .= '<tr><th>Post ID</th><th>Title</th><th>Tags</th><th>Suggested Tags</th></tr>';
        $formcode = qa_get_form_security_code('tag-review');

        foreach ($results as $row) {
            $postid = $row['postid'];
            $suggested_tags = htmlspecialchars($row['suggested_tags']);
            $original_tags = htmlspecialchars($row['tags']);

            $html .= "<tr>
                <td><a href='" . qa_q_path_html($postid, '', true) . "' target='_blank'>$postid</a></td>
                <td>" . qa_html($row['title']) . "</td>
                <td>$original_tags</td>
                <td><form method='post' action='" . qa_path_html('tag-review') . "'>
                    <input type='hidden' name='reviewid' value='" . (int)$row['id'] . "'>
                    <input type='hidden' name='postid' value='" . (int)$postid . "'>
                    <input type='hidden' name='code' value='" . qa_html($formcode) . "'>
                    <input type='text' name='suggested_tags' value='{$suggested_tags}'>
                    <button type='submit' name='approve' class='tr-btn tr-ok'>Approve</button>
                    <button type='submit' name='reject' class='tr-btn tr-no'>Reject</button>
                </form></td>
            </tr>";
        }

        $html .= '</table>';

        $content['custom'] = $html;

        // Handle form submissions
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && qa_get_logged_in_level() >= QA_USER_LEVEL_ADMIN) {
            if (!qa_check_form_security_code('tag-review', qa_post_text('code'))) {
                $content['error'] = 'Form expired, please try again.';
                return $content;
            }
            $id = (int)qa_post_text('reviewid');
            $postid = (int)qa_post_text('postid');
            $tags = qa_post_text('suggested_tags');

            if (isset($_POST['approve'])) {
                qa_post_set_content($postid, null, null, null, qa_tagstring_to_tags($tags), null, null, qa_get_logged_in_userid());
                qa_db_query_sub(
                    'UPDATE ^tag_suggestions SET status="approved", suggested_tags=$ WHERE id=#',
                    $tags, $id
                );
            } elseif (isset($_POST['reject'])) {
                qa_db_query_sub(
                    'UPDATE ^tag_suggestions SET status="rejected" WHERE id=#',
                    $id
                );
            }

            qa_redirect('tag-review');
        }

        return $content;
    }
}

