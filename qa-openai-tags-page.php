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

    private static function splitTags($s)
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$s)), 'strlen')));
    }

    /**
     * Applies one decision to a suggestion. 'add' / 'remove' apply part of the change and keep the
     * suggestion pending while the rest is undecided; 'all' applies the (edited) tag list; 'reject' closes it.
     */
    private function applyAction($id, $action, $editedTags = null)
    {
        $row = qa_db_read_one_assoc(qa_db_query_sub(
            'SELECT a.id, a.postid, a.suggested_tags, b.tags FROM ^tag_suggestions a JOIN ^posts b ON b.postid = a.postid WHERE a.id = # AND a.status IS NULL',
            $id
        ), true);
        if (!$row) {
            return;
        }
        $postid = (int)$row['postid'];
        $cur = self::splitTags($row['tags']);
        $sug = self::splitTags($row['suggested_tags']);

        if ($action === 'reject') {
            qa_db_query_sub('UPDATE ^tag_suggestions SET status="rejected" WHERE postid=# AND status IS NULL', $postid);
            return;
        }

        if ($action === 'add') {
            $new = array_values(array_unique(array_merge($cur, array_diff($sug, $cur))));
        } elseif ($action === 'remove') {
            $new = array_values(array_intersect($cur, $sug));
        } elseif ($action === 'all') {
            $new = self::splitTags($editedTags !== null ? $editedTags : $row['suggested_tags']);
            $sug = $new;
        } else {
            return;
        }

        if ($new !== $cur) {
            qa_post_set_content($postid, null, null, null, $new, null, null, qa_get_logged_in_userid());
        }
        // older pending suggestions for the question are superseded by this one
        qa_db_query_sub('UPDATE ^tag_suggestions SET status="rejected" WHERE postid=# AND status IS NULL AND id<>#', $postid, $id);
        if (!array_diff($sug, $new) && !array_diff($new, $sug)) {
            qa_db_query_sub('UPDATE ^tag_suggestions SET status="approved", suggested_tags=$ WHERE id=#', implode(',', $new), $id);
        }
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

        $filter = qa_get('filter') === 'untagged' ? 'untagged' : '';
        $tagFilter = $filter ? '' : trim((string)qa_get('tag'));
        $start = max(0, (int)qa_get('start'));
        $pageSize = 50;
        $params = array_filter(['filter' => $filter, 'tag' => $tagFilter, 'start' => $start ?: null]);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!qa_check_form_security_code('tag-review', qa_post_text('code'))) {
                $content['error'] = 'Form expired, please try again.';
                return $content;
            }
            $edited = (array)($_POST['tags'] ?? []);
            $rowAction = (array)($_POST['act'] ?? []);
            if ($rowAction) {
                $id = (int)key($rowAction);
                $this->applyAction($id, (string)current($rowAction), isset($edited[$id]) ? (string)$edited[$id] : null);
            } elseif (in_array($bulk = qa_post_text('bulk'), ['add', 'remove', 'all', 'reject'], true)) {
                foreach ((array)($_POST['sel'] ?? []) as $id) {
                    $id = (int)$id;
                    $this->applyAction($id, $bulk, isset($edited[$id]) ? (string)$edited[$id] : null);
                }
            }
            qa_redirect('tag-review', array_diff_key($params, ['start' => 1]) + ($start ? ['start' => $start] : []));
        }

        $where = '';
        $args = [];
        if ($filter === 'untagged') {
            $where = " AND (b.tags IS NULL OR b.tags = '')";
        } elseif ($tagFilter !== '') {
            $where = ' AND FIND_IN_SET($, b.tags)';
            $args[] = $tagFilter;
        }

        // Latest pending suggestion per question
        $baseSql = 'FROM ^tag_suggestions a
             JOIN (SELECT postid, MAX(id) AS id, COUNT(*) AS n FROM ^tag_suggestions WHERE status IS NULL GROUP BY postid) c ON c.id = a.id
             JOIN ^posts b ON b.postid = a.postid
             WHERE 1' . $where;
        $total = (int)qa_db_read_one_value(qa_db_query_sub('SELECT COUNT(*) ' . $baseSql, ...$args));
        $results = qa_db_read_all_assoc(qa_db_query_sub(
            'SELECT a.id, a.suggested_tags, b.title, b.tags, a.postid, c.n ' . $baseSql . ' ORDER BY a.created DESC LIMIT #,#',
            ...array_merge($args, [$start, $pageSize])
        ));

        $html = '<style>
.tr-wrap{--tr-text:#212121;--tr-muted:#757575;--tr-border:#e0e0e0;--tr-head:#f5f5f5;--tr-hover:#fafafa;--tr-link:#1565c0;--tr-input:#fff;--tr-chip:#eeeeee;--tr-add:#1b5e20;--tr-add-bg:#e8f5e9;--tr-del:#b71c1c;--tr-del-bg:#ffebee;color:var(--tr-text)}
html[data-theme="dark"] .tr-wrap{--tr-text:#e0e0e0;--tr-muted:#9e9e9e;--tr-border:#444;--tr-head:#2a2a2a;--tr-hover:#252525;--tr-link:#64b5f6;--tr-input:#1e1e1e;--tr-chip:#333;--tr-add:#81c784;--tr-add-bg:#1b3a24;--tr-del:#ef9a9a;--tr-del-bg:#3a1c1c}
.tr-wrap a{color:var(--tr-link)}
.tr-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 10px;font-size:13px}
.tr-bar input[type=text],.tr-wrap td input[type=text]{box-sizing:border-box;padding:5px 8px;border:1px solid var(--tr-border);border-radius:4px;background:var(--tr-input);color:var(--tr-text);font-size:12.5px}
.tr-table{width:100%;border-collapse:collapse;font-size:14px;table-layout:fixed}
.tr-table th,.tr-table td{padding:8px 10px;border-bottom:1px solid var(--tr-border);text-align:left;vertical-align:top;overflow-wrap:anywhere}
.tr-table th{background:var(--tr-head);font-weight:600}
.tr-table tr:hover td{background:var(--tr-hover)}
.tr-col-sel{width:28px}.tr-col-id{width:64px}.tr-col-title{width:22%}
.tr-title{font-size:12.5px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.tr-muted{font-size:11.5px;color:var(--tr-muted)}
.tr-chip{display:inline-block;padding:1px 8px;margin:0 4px 4px 0;border-radius:10px;font-size:12px;background:var(--tr-chip)}
.tr-add{background:var(--tr-add-bg);color:var(--tr-add)}
.tr-add::before{content:"+ "}
.tr-del{background:var(--tr-del-bg);color:var(--tr-del);text-decoration:line-through}
.tr-same{color:var(--tr-muted)}
.tr-wrap td input[type=text]{width:100%;margin:4px 0 6px}
.tr-btn{padding:3px 10px;border-radius:4px;border:1px solid var(--tr-border);background:transparent;color:var(--tr-text);cursor:pointer;font-size:12.5px;margin:0 4px 4px 0;text-decoration:none;display:inline-block}
.tr-btn-add{border-color:#2e7d32;color:var(--tr-add)}
.tr-btn-del{border-color:#c62828;color:var(--tr-del)}
.tr-btn-all{background:#28a745;border-color:#28a745;color:#fff}
.tr-btn-no{border-color:#dc3545;color:#dc3545}
.tr-btn.on{background:var(--tr-head);font-weight:600}
</style>';

        $html .= '<div class="tr-wrap">';

        // Filters
        $html .= '<form method="get" action="' . qa_path_html('tag-review') . '" class="tr-bar">';
        $html .= '<a class="tr-btn' . (!$filter && $tagFilter === '' ? ' on' : '') . '" href="' . qa_path_html('tag-review') . '">All</a>';
        $html .= '<a class="tr-btn' . ($filter ? ' on' : '') . '" href="' . qa_path_html('tag-review', ['filter' => 'untagged']) . '">No tags</a>';
        $html .= '<input type="text" name="tag" value="' . qa_html($tagFilter) . '" placeholder="Has tag, e.g. cat2024" style="width:200px">';
        $html .= '<button type="submit" class="tr-btn">Filter</button>';
        $html .= '<span class="tr-muted">' . $total . ' question(s) with pending suggestions'
            . ($total > $pageSize ? ' &middot; showing ' . ($start + 1) . '&ndash;' . min($total, $start + $pageSize) : '') . '</span>';
        $html .= '<span class="tr-muted"><span class="tr-chip tr-add">added</span><span class="tr-chip tr-del">removed</span><span class="tr-chip tr-same">unchanged</span></span>';
        $html .= '</form>';

        $html .= '<form method="post" action="' . qa_path_html('tag-review', $params) . '">';
        $html .= '<input type="hidden" name="code" value="' . qa_html(qa_get_form_security_code('tag-review')) . '">';

        // Bulk actions
        $html .= '<div class="tr-bar"><span>Selected:</span>'
            . '<button type="submit" name="bulk" value="add" class="tr-btn tr-btn-add" onclick="return trSel()">Approve additions</button>'
            . '<button type="submit" name="bulk" value="remove" class="tr-btn tr-btn-del" onclick="return trSel()">Approve removals</button>'
            . '<button type="submit" name="bulk" value="all" class="tr-btn tr-btn-all" onclick="return trSel()">Approve all</button>'
            . '<button type="submit" name="bulk" value="reject" class="tr-btn tr-btn-no" onclick="return trSel()">Reject</button></div>';

        $html .= '<table class="tr-table">';
        $html .= '<tr><th class="tr-col-sel"><input type="checkbox" title="Select all on this page" onclick="document.querySelectorAll(\'.tr-sel\').forEach(function(c){c.checked=this.checked},this)"></th>'
            . '<th class="tr-col-id">Post</th><th class="tr-col-title">Title</th><th>Change</th></tr>';

        foreach ($results as $row) {
            $id = (int)$row['id'];
            $postid = (int)$row['postid'];
            $cur = self::splitTags($row['tags']);
            $sug = self::splitTags($row['suggested_tags']);
            $added = array_diff($sug, $cur);
            $removed = array_diff($cur, $sug);

            $chips = '';
            foreach ($sug as $t) {
                $chips .= '<span class="tr-chip ' . (in_array($t, $cur, true) ? 'tr-same' : 'tr-add') . '">' . qa_html($t) . '</span>';
            }
            foreach ($removed as $t) {
                $chips .= '<span class="tr-chip tr-del">' . qa_html($t) . '</span>';
            }
            if (!$added && !$removed) {
                $chips .= '<span class="tr-muted">no change</span>';
            }

            $buttons = '';
            if ($added) {
                $buttons .= '<button type="submit" name="act[' . $id . ']" value="add" class="tr-btn tr-btn-add">Add +' . count($added) . '</button>';
            }
            if ($removed) {
                $buttons .= '<button type="submit" name="act[' . $id . ']" value="remove" class="tr-btn tr-btn-del">Remove &minus;' . count($removed) . '</button>';
            }
            $buttons .= '<button type="submit" name="act[' . $id . ']" value="all" class="tr-btn tr-btn-all" title="Set the tags to the edited list above">Apply edited</button>'
                . '<button type="submit" name="act[' . $id . ']" value="reject" class="tr-btn tr-btn-no">Reject</button>';
            $older = $row['n'] > 1 ? ' <span class="tr-muted">(+' . ($row['n'] - 1) . ' older suggestion(s) will be closed)</span>' : '';

            $html .= '<tr>'
                . '<td><input type="checkbox" class="tr-sel" name="sel[]" value="' . $id . '"></td>'
                . '<td><a href="' . qa_q_path_html($postid, $row['title']) . '" target="_blank">' . $postid . '</a></td>'
                . '<td><div class="tr-title" title="' . qa_html($row['title']) . '">' . qa_html($row['title']) . '</div></td>'
                . '<td>' . $chips . $older
                . '<input type="text" name="tags[' . $id . ']" value="' . qa_html(implode(',', $sug)) . '" title="Tag list used by Apply edited">'
                . $buttons . '</td>'
                . '</tr>';
        }
        if (!$results) {
            $html .= '<tr><td colspan="4" class="tr-muted">No pending suggestions' . ($filter || $tagFilter !== '' ? ' for this filter' : '') . '.</td></tr>';
        }
        $html .= '</table></form>';

        // Paging
        if ($total > $pageSize) {
            $html .= '<div class="tr-bar" style="margin-top:10px">';
            if ($start > 0) {
                $html .= '<a class="tr-btn" href="' . qa_path_html('tag-review', ['start' => max(0, $start - $pageSize)] + $params) . '">&larr; Newer</a>';
            }
            if ($start + $pageSize < $total) {
                $html .= '<a class="tr-btn" href="' . qa_path_html('tag-review', ['start' => $start + $pageSize] + $params) . '">Older &rarr;</a>';
            }
            $html .= '</div>';
        }
        $html .= '<script>function trSel(){if(!document.querySelector(".tr-sel:checked")){alert("Select at least one row.");return false;}return true;}</script>';
        $html .= '</div>';

        $content['custom'] = $html;
        return $content;
    }
}
