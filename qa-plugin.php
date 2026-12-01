<?php

if (!defined('QA_VERSION')) {
	header('Location: ../../');
	exit;
}

qa_register_plugin_module('module', 'qa-tag-review-admin.php', 'qa_tag_review_admin', 'Tag Review Admin');
qa_register_plugin_module('event', 'qa-openai-tags-event.php', 'openai_tags_event', 'Tag Review Event');

qa_register_plugin_module(
	'page',
	'qa-openai-tags-page.php',
	'openai_tags_review_page',
	'OpenAI Tag Review Page'
);

function get_usable_tags() {
	$tags = qa_book_get('book_plugin_specialtags',true);
	$tags1 = explode(",", $tags);
	$extra_tags = qa_book_get('extra_filter_tags',true);
	$tags2 = explode(",", $extra_tags);
	$ctags=array_keys(qa_db_single_select(qa_db_popular_tags_selectspec(0, QA_DB_RETRIEVE_COMPLETE_TAGS)));
	$out = array_diff($ctags, $tags1, $tags2);
	// Exclude any tags containing certain substrings
	$out = array_filter($out, function($tag) {
		return strpos($tag, 'goclasses') === false &&
			strpos($tag, 'go-') === false &&
			strpos($tag, 'test-series') === false;
	});
	return $out;
}


function qa_tag_review_call_openai($post_data, $is_category=null, $allow_new_tags=False, $detect_spam=false) {
	$apikey = qa_opt('openai_api_key');
	$url = 'https://api.openai.com/v1/chat/completions';

	$title = @$post_data['title'];
	$tags = @$post_data['tags'];
	$content = @$post_data['content'];

	if(!$allow_new_tags) {
		$ctags = implode(",", get_usable_tags());
		$prompt_text = "Make sure that the chosen tags are from the ones in $ctags.";
	}
	else{
		$ctags = '';
		$prompt_text = "";
	}
	$query = "select distinct tags from ^categories where categoryid not in (select parentid from ^categories where parentid is not null) ";
	$cat_tags = qa_db_read_all_values(qa_db_query_sub($query));
	$cat_tags_i = implode(",", $cat_tags);

	$prompt = "Question:\nTitle: $title\n Full Text: $content\nCurrent Tags: " . $tags;
	$data = [
		"model" => qa_opt('openai_model'),
		"messages" => [
			["role" => "system", "content" => "You are a helpful assistant who suggests appropriate comma separated tags for Q&A posts. $prompt_text Try to include one from these tags if applicable: $cat_tags_i. Do not include any preceding #"],
			["role" => "user", "content" => $prompt]
		]
	];
	if($is_category) {
		$data["messages"][0]["content"] = "You are a helpful assistant who suggests the exact category tag for Q&A posts. Make sure that the chosen tag is exactly one from: $cat_tags_i. Do not include any preceding #";
	
		$data["messages"][1]["content"] = "Question Text: $content";
	} elseif ($detect_spam) {
		$data["messages"][0]["content"] .= " First decide whether the post is spam. Spam includes advertising, betting/casino/gambling promotion, SEO or backlink content, promotional articles or blog posts about products, services, clinics, companies or courses, and any text that is not a genuine question related to studying or exam preparation. If it is spam, reply with exactly SPAM and nothing else.";
	}



	$options = [

		'http' => [
			'method' => 'POST',
			'header' => [
				"Content-Type: application/json",
				"Authorization: Bearer $apikey"
			],
			'content' => json_encode($data),
			'timeout' => 20
		]
	];

	$context = stream_context_create($options);
	$result = file_get_contents($url, false, $context);
	//print_r($result);
	if ($result !== false) {
		$response = json_decode($result, true);
		$content = $response['choices'][0]['message']['content'] ?? null;
		if ($content === null) {
			return null;
		}
		if ($detect_spam && strtoupper(trim($content, " \t\n\r.")) === 'SPAM') {
			return 'SPAM';
		}
		$tags = array_filter(array_map(function ($t) {
			return trim(ltrim(trim($t), '#'));
		}, explode(',', $content)), 'strlen');
		return implode(',', array_unique($tags));
	}

	return null;
}
