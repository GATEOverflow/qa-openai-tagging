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
                'nav' => 'F',
            ),
        );
    }

    private static function splitTags($s)
    {
        $s = preg_replace('/^\s*(suggested\s+)?tags?\s*:\s*/i', '', (string)$s);
        return qa_tag_review_normalize(explode(',', $s));
    }

    /** Tags a suggestion would add; exam/paper tags are never added by review. */
    private static function addedTags(array $cur, array $sug)
    {
        return array_values(array_filter(array_diff($sug, $cur), function ($t) {
            return !qa_tag_review_is_exam_tag($t);
        }));
    }

    /** The subset of $tags already used on this site, as a lookup set. */
    private static function existingWords(array $tags)
    {
        return $tags ? array_flip(qa_db_read_all_values(qa_db_query_sub(
            'SELECT word FROM ^words WHERE tagcount > 0 AND word IN ($)', array_values(array_unique($tags))
        ))) : [];
    }

    /**
     * Applies one decision to a suggestion. 'add' / 'remove' apply part of the change and keep the
     * suggestion pending while the rest is undecided; 'all' applies the (edited) tag list; 'reject' closes it.
     */
    private function filterSql($filter, $tagFilter)
    {
        $where = '';
        $args = [];
        if ($filter === 'untagged') {
            $where = " AND (b.tags IS NULL OR b.tags = '')";
        } elseif ($tagFilter !== '') {
            $where = ' AND FIND_IN_SET($, b.tags)';
            $args[] = $tagFilter;
        }
        $sql = 'FROM ^tag_suggestions a
             JOIN (SELECT postid, MAX(id) AS id, COUNT(*) AS n FROM ^tag_suggestions WHERE status IS NULL GROUP BY postid) c ON c.id = a.id
             JOIN ^posts b ON b.postid = a.postid
             WHERE b.type = \'Q\' AND b.closedbyid IS NULL' . $where;
        return [$sql, $args];
    }

    /**
     * Approves or rejects one suggested tag for one suggestion. The suggestion closes once none of its additions are left.
     */
    private function tagDecision($id, $tag, $approve)
    {
        $row = qa_db_read_one_assoc(qa_db_query_sub(
            'SELECT a.id, a.postid, a.suggested_tags, b.tags FROM ^tag_suggestions a JOIN ^posts b ON b.postid = a.postid WHERE a.id = # AND a.status IS NULL',
            $id
        ), true);
        if (!$row) {
            return;
        }
        $cur = self::splitTags($row['tags']);
        $sug = self::splitTags($row['suggested_tags']);
        if (!in_array($tag, self::addedTags($cur, $sug), true)) {
            return;
        }
        if ($approve) {
            $cur[] = $tag;
            qa_post_set_content((int)$row['postid'], null, null, null, $cur, null, null, qa_get_logged_in_userid());
        } else {
            $sug = array_values(array_diff($sug, [$tag]));
            qa_db_query_sub('UPDATE ^tag_suggestions SET suggested_tags=$ WHERE id=#', implode(',', $sug), $id);
        }
        if (!self::addedTags($cur, $sug)) {
            qa_db_query_sub('UPDATE ^tag_suggestions SET status=$ WHERE id=#', $approve ? 'approved' : 'rejected', $id);
        }
    }

    private function pendingIds($filter, $tagFilter)
    {
        [$sql, $args] = $this->filterSql($filter, $tagFilter);
        return qa_db_read_all_values(qa_db_query_sub('SELECT a.id ' . $sql, ...$args));
    }

    private function applyAction($id, $action, $editedTags = null, $skipNew = false)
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

        if ($action === 'norem') {
            // drop the removals from the suggestion; additions stay pending
            $kept = array_values(array_unique(array_merge($cur, self::addedTags($cur, $sug))));
            if (!array_diff($kept, $cur)) {
                qa_db_query_sub('UPDATE ^tag_suggestions SET status="rejected" WHERE id=#', $id);
            } else {
                qa_db_query_sub('UPDATE ^tag_suggestions SET suggested_tags=$ WHERE id=#', implode(',', $kept), $id);
            }
            return;
        }

        if ($action === 'add') {
            $added = self::addedTags($cur, $sug);
            $pendingNew = $skipNew ? array_diff_key(array_flip($added), self::existingWords($added)) : [];
            $new = array_values(array_unique(array_merge($cur, array_diff($added, array_keys($pendingNew)))));
            // removals are opt-in, so approving the additions completes the suggestion unless new tags were held back
            $sug = array_merge($new, array_keys($pendingNew));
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

    private function renderTagView(array $rows, $focus, array $params)
    {
        // suggested tag => rows that would get it
        $byTag = [];
        foreach ($rows as $row) {
            $cur = self::splitTags($row['tags']);
            foreach (self::addedTags($cur, self::splitTags($row['suggested_tags'])) as $t) {
                $byTag[$t][] = $row;
            }
        }
        uksort($byTag, function ($a, $b) use ($byTag) {
            return count($byTag[$b]) <=> count($byTag[$a]) ?: strcmp($a, $b);
        });
        $existing = $byTag ? array_flip(qa_db_read_all_values(qa_db_query_sub(
            'SELECT word FROM ^words WHERE tagcount > 0 AND word IN ($)', array_keys($byTag)
        ))) : [];
        $code = '<input type="hidden" name="code" value="' . qa_html(qa_get_form_security_code('tag-review')) . '">';
        $listParams = array_diff_key($params, ['focus' => 1, 'start' => 1]);
        $chip = function ($t) use ($existing) {
            return '<span class="tr-chip ' . (isset($existing[$t]) ? 'tr-add' : 'tr-new') . '">' . qa_html($t) . '</span>';
        };

        if ($focus !== '' && isset($byTag[$focus])) {
            $items = $byTag[$focus];
            $html = '<div class="tr-bar"><a class="tr-btn" href="' . qa_path_html('tag-review', $listParams) . '">&larr; All tags</a>'
                . $chip($focus) . '<span class="tr-muted">suggested for ' . count($items) . ' question(s)</span></div>';
            $html .= '<form method="post" action="' . qa_path_html('tag-review', $params) . '">' . $code
                . '<input type="hidden" name="tagname" value="' . qa_html($focus) . '">'
                . '<div class="tr-bar"><span>Selected:</span>'
                . '<button type="submit" name="tagact" value="approve" class="tr-btn tr-btn-add" onclick="return trSel()">Add tag</button>'
                . '<button type="submit" name="tagact" value="reject" class="tr-btn tr-btn-no" onclick="return trSel()">Reject tag</button></div>';
            $html .= '<table class="tr-table"><tr><th class="tr-col-sel"><input type="checkbox" checked title="Select all" onclick="document.querySelectorAll(\'.tr-sel\').forEach(function(c){c.checked=this.checked},this)"></th>'
                . '<th class="tr-col-id">Post</th><th>Title</th><th style="width:35%">Current tags</th></tr>';
            foreach ($items as $row) {
                $html .= '<tr><td><input type="checkbox" class="tr-sel" name="sel[]" value="' . (int)$row['id'] . '" checked></td>'
                    . '<td><a href="' . qa_q_path_html((int)$row['postid'], $row['title']) . '" target="_blank">' . (int)$row['postid'] . '</a></td>'
                    . '<td><div class="tr-title">' . qa_html($row['title']) . '</div></td>'
                    . '<td class="tr-muted">' . qa_html(implode(', ', self::splitTags($row['tags']))) . '</td></tr>';
            }
            return $html . '</table></form>';
        }

        $html = '<p class="tr-muted">' . count($byTag) . ' suggested tag(s) across ' . count($rows) . ' question(s). '
            . 'Approving or rejecting a tag here only decides that tag; a question\'s suggestion closes once nothing is left to add.</p>';
        $html .= '<table class="tr-table"><tr><th>Tag</th><th style="width:90px">Questions</th><th style="width:330px">Action</th></tr>';
        foreach (array_slice($byTag, 0, 300, true) as $t => $items) {
            $ids = implode(',', array_map(function ($r) { return (int)$r['id']; }, $items));
            $n = count($items);
            $html .= '<tr><td><a href="' . qa_path_html('tag-review', $listParams + ['focus' => $t]) . '">' . $chip($t) . '</a></td>'
                . '<td>' . $n . '</td>'
                . '<td><form method="post" action="' . qa_path_html('tag-review', $params) . '" style="display:inline">' . $code
                . '<input type="hidden" name="tagname" value="' . qa_html($t) . '"><input type="hidden" name="tagids" value="' . $ids . '">'
                . '<input type="hidden" name="tagall" value="1">'
                . '<button type="submit" name="tagact" value="approve" class="tr-btn tr-btn-add" onclick="return confirm(' . qa_html(json_encode("Add \"$t\" to all $n question(s)?")) . ')">Add to all ' . $n . '</button>'
                . '<button type="submit" name="tagact" value="reject" class="tr-btn tr-btn-no" onclick="return confirm(' . qa_html(json_encode("Reject \"$t\" for all $n question(s)?")) . ')">Reject for all</button>'
                . '<a class="tr-btn" href="' . qa_path_html('tag-review', $listParams + ['focus' => $t]) . '">Review</a>'
                . '</form></td></tr>';
        }
        if (!$byTag) {
            $html .= '<tr><td colspan="3" class="tr-muted">No pending tag additions.</td></tr>';
        }
        return $html . '</table>';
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
        $showRemovals = qa_get('removals') === '1';
        $view = qa_get('view') === 'tags' ? 'tags' : '';
        $focus = $view ? trim((string)qa_get('focus')) : '';
        if ($view) {
            $showRemovals = false;
        }
        $noNew = qa_get('nonew') === '1';
        $params = array_filter(['filter' => $filter, 'tag' => $tagFilter, 'view' => $view ?: null, 'focus' => $focus !== '' ? $focus : null,
            'removals' => $showRemovals ? '1' : null, 'nonew' => $noNew ? '1' : null, 'start' => $start ?: null]);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!qa_check_form_security_code('tag-review', qa_post_text('code'))) {
                $content['error'] = 'Form expired, please try again.';
                return $content;
            }
            $edited = (array)($_POST['tags'] ?? []);
            $rowAction = (array)($_POST['act'] ?? []);
            if ($rowAction) {
                $id = (int)key($rowAction);
                $this->applyAction($id, (string)current($rowAction), isset($edited[$id]) ? (string)$edited[$id] : null, $noNew);
            } elseif (in_array($bulk = qa_post_text('bulk'), ['add', 'remove', 'all', 'reject', 'norem'], true)) {
                foreach ((array)($_POST['sel'] ?? []) as $id) {
                    $id = (int)$id;
                    $this->applyAction($id, $bulk, isset($edited[$id]) ? (string)$edited[$id] : null, $noNew);
                }
            } elseif (qa_post_text('norem_all')) {
                foreach ($this->pendingIds($filter, $tagFilter) as $id) {
                    $this->applyAction((int)$id, 'norem');
                }
            } elseif (in_array($tagAct = qa_post_text('tagact'), ['approve', 'reject'], true) && ($tagName = trim((string)qa_post_text('tagname'))) !== '') {
                $ids = qa_post_text('tagall') ? explode(',', (string)qa_post_text('tagids')) : (array)($_POST['sel'] ?? []);
                foreach ($ids as $id) {
                    $this->tagDecision((int)$id, $tagName, $tagAct === 'approve');
                }
            }
            qa_redirect('tag-review', array_diff_key($params, ['start' => 1]) + ($start ? ['start' => $start] : []));
        }

        // Latest pending suggestion per question, keeping only rows with something to review in this mode
        [$baseSql, $args] = $this->filterSql($filter, $tagFilter);
        $all = qa_db_read_all_assoc(qa_db_query_sub(
            'SELECT a.id, a.suggested_tags, b.title, b.tags, a.postid, c.n ' . $baseSql . ' ORDER BY a.created DESC', ...$args
        ));
        if ($noNew) {
            $sugAll = [];
            foreach ($all as $row) {
                $sugAll = array_merge($sugAll, self::addedTags(self::splitTags($row['tags']), self::splitTags($row['suggested_tags'])));
            }
            $known = self::existingWords($sugAll);
            foreach ($all as &$row) {
                $cur = self::splitTags($row['tags']);
                $row['suggested_tags'] = implode(',', array_filter(self::splitTags($row['suggested_tags']), function ($t) use ($cur, $known) {
                    return in_array($t, $cur, true) || isset($known[$t]);
                }));
            }
            unset($row);
        }
        $all = array_values(array_filter($all, function ($row) use ($showRemovals) {
            $cur = self::splitTags($row['tags']);
            $sug = self::splitTags($row['suggested_tags']);
            return self::addedTags($cur, $sug) || ($showRemovals && array_diff($cur, $sug));
        }));
        $total = count($all);
        $results = array_slice($all, $start, $pageSize);

        $html = '<style>
.tr-wrap{--tr-text:#212121;--tr-muted:#757575;--tr-border:#e0e0e0;--tr-head:#f5f5f5;--tr-hover:#fafafa;--tr-link:#1565c0;--tr-input:#fff;--tr-chip:#eeeeee;--tr-add:#1b5e20;--tr-add-bg:#e8f5e9;--tr-del:#b71c1c;--tr-del-bg:#ffebee;--tr-new:#e65100;--tr-new-bg:#fff3e0;color:var(--tr-text)}
html[data-theme="dark"] .tr-wrap{--tr-text:#e0e0e0;--tr-muted:#9e9e9e;--tr-border:#444;--tr-head:#2a2a2a;--tr-hover:#252525;--tr-link:#64b5f6;--tr-input:#1e1e1e;--tr-chip:#333;--tr-add:#81c784;--tr-add-bg:#1b3a24;--tr-del:#ef9a9a;--tr-del-bg:#3a1c1c;--tr-new:#ffb74d;--tr-new-bg:#3e2700}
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
.tr-new{background:var(--tr-new-bg);color:var(--tr-new);border:1px dashed var(--tr-new)}
.tr-new::before{content:"+ new: "}
.tr-del{background:var(--tr-del-bg);color:var(--tr-del);text-decoration:line-through}
.tr-same{color:var(--tr-muted)}
.tr-wrap td input[type=text]{width:100%;margin:4px 0 6px}
.tr-btn{padding:3px 10px;border-radius:4px;border:1px solid var(--tr-border);background:transparent;color:var(--tr-text);cursor:pointer;font-size:12.5px;margin:0 4px 4px 0;text-decoration:none;display:inline-block}
.tr-btn-add{border-color:#2e7d32;color:var(--tr-add)}
.tr-btn-del{border-color:#c62828;color:var(--tr-del)}
.tr-btn-all{background:#28a745;border-color:#28a745;color:#fff}
.tr-btn-no{border-color:#dc3545;color:#dc3545}
.tr-btn.on{background:var(--tr-head);font-weight:600}
.tr-ac{position:absolute;z-index:1000;min-width:220px;max-height:260px;overflow:auto;background:var(--tr-input);border:1px solid var(--tr-border);border-radius:4px;box-shadow:0 4px 12px rgba(0,0,0,.15);font-size:12.5px}
.tr-ac div{padding:5px 10px;cursor:pointer;color:var(--tr-text)}
.tr-ac div.on,.tr-ac div:hover{background:var(--tr-head)}
.tr-ac small{color:var(--tr-muted)}
</style>';

        $html .= '<div class="tr-wrap"' . (qa_load_module('page', 'Tag Hierarchy') ? ' data-ac="' . qa_path_html('tag-quick-search') . '"' : '') . '>';

        // Filters
        $html .= '<form method="get" action="' . qa_path_html('tag-review') . '" class="tr-bar">';
        $html .= '<a class="tr-btn' . (!$filter && $tagFilter === '' ? ' on' : '') . '" href="' . qa_path_html('tag-review') . '">All</a>';
        $html .= '<a class="tr-btn' . ($filter ? ' on' : '') . '" href="' . qa_path_html('tag-review', ['filter' => 'untagged']) . '">No tags</a>';
        $html .= '<input type="text" name="tag" value="' . qa_html($tagFilter) . '" placeholder="Has tag, e.g. cat2024" style="width:200px" autocomplete="off" data-tag-ac="single">';
        $html .= '<button type="submit" class="tr-btn">Filter</button>';
        $toggleParams = array_diff_key($params, ['start' => 1, 'removals' => 1]) + ($showRemovals ? [] : ['removals' => '1']);
        $viewParams = array_diff_key($params, ['start' => 1, 'view' => 1, 'focus' => 1, 'removals' => 1]);
        $html .= '<a class="tr-btn' . (!$view ? ' on' : '') . '" href="' . qa_path_html('tag-review', $viewParams) . '">By question</a>'
            . '<a class="tr-btn' . ($view ? ' on' : '') . '" href="' . qa_path_html('tag-review', $viewParams + ['view' => 'tags']) . '">By tag</a>';
        $newParams = array_diff_key($params, ['start' => 1, 'nonew' => 1, 'focus' => 1]) + ($noNew ? [] : ['nonew' => '1']);
        $html .= '<a class="tr-btn' . ($noNew ? ' on' : '') . '" href="' . qa_path_html('tag-review', $newParams) . '" title="Hide suggested tags not yet used on this site">'
            . ($noNew ? 'Show new tags' : 'Hide new tags') . '</a>';
        if (!$view) {
            $html .= '<a class="tr-btn' . ($showRemovals ? ' on' : '') . '" href="' . qa_path_html('tag-review', $toggleParams) . '" title="AI suggestions often omit existing tags; removals are hidden unless shown here">'
                . ($showRemovals ? 'Hide removals' : 'Show removals') . '</a>';
        }
        $html .= '<span class="tr-muted">' . $total . ' question(s) with pending suggestions'
            . ($total > $pageSize ? ' &middot; showing ' . ($start + 1) . '&ndash;' . min($total, $start + $pageSize) : '') . '</span>';
        $html .= '<span class="tr-muted"><span class="tr-chip tr-add">added</span><span class="tr-chip tr-new" title="Tag not used on this site yet">tag</span><span class="tr-chip tr-del">removed</span><span class="tr-chip tr-same">unchanged</span></span>';
        $html .= '</form>';

        if ($view) {
            $html .= $this->renderTagView($all, $focus, $params);
        } else {
        $html .= '<form method="post" action="' . qa_path_html('tag-review', $params) . '">';
        $html .= '<input type="hidden" name="code" value="' . qa_html(qa_get_form_security_code('tag-review')) . '">';

        // Bulk actions
        $html .= '<div class="tr-bar"><span>Selected:</span>'
            . '<button type="submit" name="bulk" value="add" class="tr-btn tr-btn-add" onclick="return trSel()">Approve additions</button>'
            . ($showRemovals
                ? '<button type="submit" name="bulk" value="remove" class="tr-btn tr-btn-del" onclick="return trSel()">Approve removals</button>'
                    . '<button type="submit" name="bulk" value="norem" class="tr-btn" onclick="return trSel()" title="Discard the removals, keep the additions pending">Reject removals</button>'
                    . '<button type="submit" name="bulk" value="all" class="tr-btn tr-btn-all" onclick="return trSel()">Approve all</button>'
                : '')
            . '<button type="submit" name="bulk" value="reject" class="tr-btn tr-btn-no" onclick="return trSel()">Reject</button>'
            . ($showRemovals
                ? '<span class="tr-muted" style="margin-left:auto">All ' . $total . ' in this view:</span>'
                    . '<button type="submit" name="norem_all" value="1" class="tr-btn" onclick="return confirm(\'Discard all tag removals in the ' . $total . ' pending suggestion(s) of this view? Additions stay pending.\')">Reject all removals</button>'
                : '')
            . '</div>';

        $html .= '<table class="tr-table">';
        $html .= '<tr><th class="tr-col-sel"><input type="checkbox" title="Select all on this page" onclick="document.querySelectorAll(\'.tr-sel\').forEach(function(c){c.checked=this.checked},this)"></th>'
            . '<th class="tr-col-id">Post</th><th class="tr-col-title">Title</th><th>Change</th></tr>';

        // tags already in use on the site, to flag brand-new suggestions
        $suggestedWords = [];
        foreach ($results as $row) {
            foreach (self::splitTags($row['suggested_tags']) as $t) $suggestedWords[$t] = true;
        }
        $existingWords = $suggestedWords ? array_flip(qa_db_read_all_values(qa_db_query_sub(
            'SELECT word FROM ^words WHERE tagcount > 0 AND word IN ($)', array_keys($suggestedWords)
        ))) : [];

        foreach ($results as $row) {
            $id = (int)$row['id'];
            $postid = (int)$row['postid'];
            $cur = self::splitTags($row['tags']);
            $sug = self::splitTags($row['suggested_tags']);
            $added = self::addedTags($cur, $sug);
            $removed = $showRemovals ? array_diff($cur, $sug) : [];

            $chips = '';
            foreach ($showRemovals ? $sug : array_merge($cur, $added) as $t) {
                if (!in_array($t, $cur, true) && !in_array($t, $added, true)) continue;
                $cls = in_array($t, $cur, true) ? 'tr-same' : (isset($existingWords[$t]) ? 'tr-add' : 'tr-new');
                $chips .= '<span class="tr-chip ' . $cls . '"' . ($cls === 'tr-new' ? ' title="Tag not used on this site yet"' : '') . '>' . qa_html($t) . '</span>';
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
                $buttons .= '<button type="submit" name="act[' . $id . ']" value="remove" class="tr-btn tr-btn-del">Remove &minus;' . count($removed) . '</button>'
                    . '<button type="submit" name="act[' . $id . ']" value="norem" class="tr-btn" title="Discard the removals, keep the additions pending">Keep tags</button>';
            }
            $buttons .= '<button type="submit" name="act[' . $id . ']" value="all" class="tr-btn tr-btn-all" title="Set the tags to the edited list above">Apply edited</button>'
                . '<button type="submit" name="act[' . $id . ']" value="reject" class="tr-btn tr-btn-no">Reject</button>';
            $older = $row['n'] > 1 ? ' <span class="tr-muted">(+' . ($row['n'] - 1) . ' older suggestion(s) will be closed)</span>' : '';

            $html .= '<tr>'
                . '<td><input type="checkbox" class="tr-sel" name="sel[]" value="' . $id . '"></td>'
                . '<td><a href="' . qa_q_path_html($postid, $row['title']) . '" target="_blank">' . $postid . '</a></td>'
                . '<td><div class="tr-title" title="' . qa_html($row['title']) . '">' . qa_html($row['title']) . '</div></td>'
                . '<td>' . $chips . $older
                . '<input type="text" name="tags[' . $id . ']" value="' . qa_html(implode(',', $showRemovals ? array_values(array_unique(array_merge(array_intersect($sug, $cur), $added))) : array_merge($cur, $added))) . '" title="Tag list used by Apply edited" autocomplete="off" data-tag-ac="list">'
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
        }
        $html .= '<script>function trSel(){if(!document.querySelector(".tr-sel:checked")){alert("Select at least one row.");return false;}return true;}</script>';
        $html .= <<<'JS'
<script>
(function () {
	var wrap = document.querySelector('.tr-wrap[data-ac]');
	if (!wrap) return;
	var endpoint = wrap.getAttribute('data-ac');
	var box = document.createElement('div');
	box.className = 'tr-ac';
	box.hidden = true;
	wrap.appendChild(box);
	var input = null, timer = null, seq = 0, active = -1;

	function token(el) {
		if (el.dataset.tagAc !== 'list') return el.value.trim();
		var before = el.value.slice(0, el.selectionStart);
		return before.slice(before.lastIndexOf(',') + 1).trim();
	}
	function close() { box.hidden = true; active = -1; }
	function pick(word) {
		if (input.dataset.tagAc === 'list') {
			var pos = input.selectionStart, v = input.value;
			var start = v.lastIndexOf(',', pos - 1) + 1, end = v.indexOf(',', pos);
			if (end < 0) end = v.length;
			var parts = v.slice(0, start).split(',').concat(v.slice(end + 1).split(',')).map(function (t) { return t.trim(); });
			var head = v.slice(0, start), tail = end < v.length ? v.slice(end) : '';
			if (parts.indexOf(word) >= 0) word = '';
			input.value = head + word + tail;
			var caret = (head + word).length;
			input.setSelectionRange(caret, caret);
		} else {
			input.value = word;
		}
		close();
		input.focus();
	}
	function show(items) {
		box.replaceChildren();
		items.forEach(function (it) {
			var d = document.createElement('div');
			d.textContent = it.word + ' ';
			var s = document.createElement('small');
			s.textContent = '(' + it.count + ')';
			d.appendChild(s);
			d.addEventListener('mousedown', function (e) { e.preventDefault(); pick(it.word); });
			box.appendChild(d);
		});
		if (!items.length) return close();
		var r = input.getBoundingClientRect(), w = wrap.getBoundingClientRect();
		box.style.left = (r.left - w.left) + 'px';
		box.style.top = (r.bottom - w.top + 2) + 'px';
		box.style.width = Math.max(220, r.width) + 'px';
		box.hidden = false;
		active = -1;
	}
	wrap.style.position = 'relative';
	wrap.addEventListener('input', function (e) {
		if (!e.target.dataset || !e.target.dataset.tagAc) return;
		input = e.target;
		clearTimeout(timer);
		var q = token(input);
		if (q.length < 2) return close();
		timer = setTimeout(function () {
			var n = ++seq, url = new URL(endpoint, location.href);
			url.searchParams.set('q', q);
			fetch(url, { headers: { Accept: 'application/json' } })
				.then(function (r) { return r.ok ? r.json() : []; })
				.then(function (items) { if (n === seq) show(items.slice(0, 12)); })
				.catch(close);
		}, 200);
	});
	wrap.addEventListener('keydown', function (e) {
		if (box.hidden || e.target !== input) return;
		var opts = box.children;
		if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
			e.preventDefault();
			if (active >= 0) opts[active].classList.remove('on');
			active = active < 0 ? (e.key === 'ArrowDown' ? 0 : opts.length - 1)
				: (active + (e.key === 'ArrowDown' ? 1 : opts.length - 1)) % opts.length;
			opts[active].classList.add('on');
		} else if ((e.key === 'Enter' || e.key === 'Tab') && active >= 0) {
			e.preventDefault();
			opts[active].dispatchEvent(new Event('mousedown'));
		} else if (e.key === 'Escape') {
			close();
		}
	});
	wrap.addEventListener('focusout', function () { setTimeout(close, 150); });
})();
</script>
JS;
        $html .= '</div>';

        $content['custom'] = $html;
        return $content;
    }
}
