<?php

class openai_tags_event {

    function process_event($event, $userid, $handle, $cookieid, $params) {
        // hidden (spam), rejected, closed or deleted questions don't need tag review
        if (in_array($event, ['q_hide', 'q_reject', 'q_delete', 'q_close'], true)) {
            qa_db_query_sub('UPDATE ^tag_suggestions SET status="rejected" WHERE postid=# AND status IS NULL', (int)$params['postid']);
            return;
        }
        if (($event !== 'q_post') && ($event !== 'q_edit') && ($event !== 'q_approve')) return;

        $postid = (int)$params['postid'];
        $title = $params['title'];
	$tags = $params['tags'];
	if($tags && $tags!= '') return;

	$query = "select title,content,tags,type,closedbyid from ^posts where postid = #";
	$result = qa_db_read_one_assoc(qa_db_query_sub($query, $postid), true);
	if (!$result || $result['type'] !== 'Q' || $result['closedbyid'] || trim((string)$result['tags']) !== '') return;
	$title = $result['title'];
	$content = $result['content'];
	
	$post_data = array();
	$post_data['title'] = $title;
	$post_data['tags'] = $tags;
	$post_data['content'] = $content;
	$suggested = qa_tag_review_call_openai($post_data, null, false, true);

        if ($suggested === 'SPAM') {
            // kept (already rejected) only as a record of the AI's spam verdict
            qa_db_query_sub(
                'INSERT INTO ^tag_suggestions (postid, suggested_tags, status, created) VALUES (#, $, "rejected", NOW())',
                $postid, '[AI: spam]'
            );
        } elseif ($suggested) {
            qa_db_query_sub(
                'INSERT INTO ^tag_suggestions (postid, suggested_tags, created) VALUES (#, $, NOW())',
                $postid, $suggested
            );
	}
	//file_put_contents("/tmp/openaiout.txt", "$prompt...$suggested", FILE_APPEND | LOCK_EX);
    }
}

