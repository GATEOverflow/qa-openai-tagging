<?php

class openai_tags_event {

    function process_event($event, $userid, $handle, $cookieid, $params) {
        if (($event !== 'q_post') && ($event !== 'q_edit')) return;

        $postid = (int)$params['postid'];
        $title = $params['title'];
	$tags = $params['tags'];
	if($tags && $tags!= '') return;

	$query = "select title,content from ^posts where postid = #";
	$result = qa_db_read_one_assoc(qa_db_query_sub($query, $postid), true);
	$title = $result['title'];
	$content = $result['content'];
	
	$post_data = array();
	$post_data['title'] = $title;
	$post_data['tags'] = $tags;
	$post_data['content'] = $content;
	$suggested = qa_tag_review_call_openai($post_data);

        if ($suggested) {
            qa_db_query_sub(
                'INSERT INTO ^tag_suggestions (postid, suggested_tags, created) VALUES (#, $, NOW())',
                $postid, $suggested
            );
	}
	//file_put_contents("/tmp/openaiout.txt", "$prompt...$suggested", FILE_APPEND | LOCK_EX);
    }
}

