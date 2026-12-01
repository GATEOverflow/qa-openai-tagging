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

        // Handle form submissions
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!qa_check_form_security_code('tag-review', qa_post_text('code'))) {
                $content['error'] = 'Form expired, please try again.';
                return $content;
            }
            $id = (int)qa_post_text('reviewid');
            $postid = (int)qa_post_text('postid');
            $tags = qa_post_text('suggested_tags');

            if (isset($_POST['approve'])) {
                qa_post_set_content($postid, null, null, null, qa_tagstring_to_tags($tags), null, null, qa_get_logged_in_userid());
                qa_db_query_sub('UPDATE ^tag_suggestions SET status="approved", suggested_tags=$ WHERE id=#', $tags, $id);
            } elseif (isset($_POST['reject'])) {
                qa_db_query_sub('UPDATE ^tag_suggestions SET status="rejected" WHERE id=#', $id);
            }
            // older pending suggestions for the same question are superseded by this decision
            qa_db_query_sub('UPDATE ^tag_suggestions SET status="rejected" WHERE postid=# AND status IS NULL', $postid);

            qa_redirect('tag-review');
        }

        // Latest pending suggestion per question
        $results = qa_db_read_all_assoc(qa_db_query_sub(
            'SELECT a.id, a.suggested_tags, b.title, b.tags, a.postid, c.n FROM ^tag_suggestions a
             JOIN (SELECT postid, MAX(id) AS id, COUNT(*) AS n FROM ^tag_suggestions WHERE status IS NULL GROUP BY postid) c ON c.id = a.id
             JOIN ^posts b ON b.postid = a.postid
             ORDER BY a.created DESC LIMIT 50'
        ));
        $pendingPosts = (int)qa_db_read_one_value(qa_db_query_sub(
            'SELECT COUNT(DISTINCT postid) FROM ^tag_suggestions WHERE status IS NULL'
        ));

        $html = '<style>
.tr-table{width:100%;border-collapse:collapse;font-size:14px;color:var(--tr-text);table-layout:fixed}
.tr-table th,.tr-table td{padding:8px 10px;border-bottom:1px solid var(--tr-border);text-align:left;vertical-align:top;overflow-wrap:anywhere}
.tr-table th{background:var(--tr-head);font-weight:600}
.tr-table tr:hover td{background:var(--tr-hover)}
.tr-table a{color:var(--tr-link)}
.tr-col-id{width:70px}.tr-col-title{width:22%}
.tr-title{font-size:12.5px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.tr-more{font-size:11px;color:var(--tr-muted)}
.tr-chip{display:inline-block;padding:1px 8px;margin:0 4px 4px 0;border-radius:10px;font-size:12px;background:var(--tr-chip);color:var(--tr-text)}
.tr-add{background:var(--tr-add-bg);color:var(--tr-add)}
.tr-add::before{content:"+ "}
.tr-del{background:var(--tr-del-bg);color:var(--tr-del);text-decoration:line-through}
.tr-same{color:var(--tr-muted)}
.tr-table input[type=text]{width:100%;box-sizing:border-box;padding:5px 8px;border:1px solid var(--tr-border);border-radius:4px;background:var(--tr-input);color:var(--tr-text);margin:4px 0 6px;font-size:12.5px}
.tr-btn{padding:4px 12px;border-radius:4px;border:1px solid;cursor:pointer;font-size:13px;margin-right:4px}
.tr-ok{background:#28a745;border-color:#28a745;color:#fff}
.tr-no{background:transparent;border-color:#dc3545;color:#dc3545}
.tr-wrap{--tr-text:#212121;--tr-muted:#757575;--tr-border:#e0e0e0;--tr-head:#f5f5f5;--tr-hover:#fafafa;--tr-link:#1565c0;--tr-input:#fff;--tr-chip:#eeeeee;--tr-add:#1b5e20;--tr-add-bg:#e8f5e9;--tr-del:#b71c1c;--tr-del-bg:#ffebee}
html[data-theme="dark"] .tr-wrap{--tr-text:#e0e0e0;--tr-muted:#9e9e9e;--tr-border:#444;--tr-head:#2a2a2a;--tr-hover:#252525;--tr-link:#64b5f6;--tr-input:#1e1e1e;--tr-chip:#333;--tr-add:#81c784;--tr-add-bg:#1b3a24;--tr-del:#ef9a9a;--tr-del-bg:#3a1c1c}
</style>';
        $html .= '<div class="tr-wrap"><p class="tr-more">' . $pendingPosts . ' questions with pending suggestions'
            . ($pendingPosts > count($results) ? ', showing latest ' . count($results) : '') . '.'
            . ' <span class="tr-chip tr-add">added</span><span class="tr-chip tr-del">removed</span><span class="tr-chip tr-same">unchanged</span></p>';
        $html .= '<table class="tr-table">';
        $html .= '<tr><th class="tr-col-id">Post</th><th class="tr-col-title">Title</th><th>Change</th></tr>';
        $formcode = qa_get_form_security_code('tag-review');
        $split = function ($s) {
            return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$s)), 'strlen')));
        };

        foreach ($results as $row) {
            $postid = (int)$row['postid'];
            $cur = $split($row['tags']);
            $sug = $split($row['suggested_tags']);

            $chips = '';
            foreach ($sug as $t) {
                $chips .= '<span class="tr-chip ' . (in_array($t, $cur, true) ? 'tr-same' : 'tr-add') . '">' . qa_html($t) . '</span>';
            }
            foreach (array_diff($cur, $sug) as $t) {
                $chips .= '<span class="tr-chip tr-del">' . qa_html($t) . '</span>';
            }
            $older = $row['n'] > 1 ? '<div class="tr-more">+' . ($row['n'] - 1) . ' older suggestion(s) will be closed</div>' : '';

            $html .= "<tr>
                <td><a href='" . qa_q_path_html($postid, '', true) . "' target='_blank'>$postid</a></td>
                <td><div class='tr-title' title='" . qa_html($row['title']) . "'>" . qa_html($row['title']) . "</div></td>
                <td>$chips $older<form method='post' action='" . qa_path_html('tag-review') . "'>
                    <input type='hidden' name='reviewid' value='" . (int)$row['id'] . "'>
                    <input type='hidden' name='postid' value='$postid'>
                    <input type='hidden' name='code' value='" . qa_html($formcode) . "'>
                    <input type='text' name='suggested_tags' value='" . qa_html(implode(',', $sug)) . "' title='Tags to set on Approve (editable)'>
                    <button type='submit' name='approve' class='tr-btn tr-ok'>Approve</button>
                    <button type='submit' name='reject' class='tr-btn tr-no'>Reject</button>
                </form></td>
            </tr>";
        }

        $html .= '</table></div>';

        $content['custom'] = $html;

        return $content;
    }
}

