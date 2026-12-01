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

/** Exam, paper, year or coaching/test-series tags: these are set by importers, never suggested by AI. */
function qa_tag_review_is_exam_tag($tag) {
	$tag = strtolower(trim($tag));
	if (preg_match('/(19|20)\d\d/', $tag)) return true;
	if (preg_match('/^(gate|cat|isro|tifr|ugc-?net|nta-?net|nielit|barc|drdo|isi|cmi|ese|ies|jam|jest|xat|iift|snap|nmat|cmat|upsc|ssc|gre|gmat)(-?(cse?|ece?|it|ec|ee|me|ce|ch|bt|in|xe|es|da|math|maths|mma|mcs|pcb|set\d*|paper\d*|\d+))*$/', $tag)) return true;
	return (bool)preg_match('/test-?series|mock|goclasses|^go-|zeal|made-?easy|^ace-|gradeup|testbook|unacademy|usermod|usergate|memorybased|pyq|previous-year|phd-test|written-test|non-gate|out-of-gate|gatebook|testsby|_test_|-test-\\d|chase-test|samplepaper|^user[a-z]|gateforum/', $tag);
}

function get_usable_tags() {
	$tags = qa_book_get('book_plugin_specialtags',true);
	$tags1 = explode(",", $tags);
	$extra_tags = qa_book_get('extra_filter_tags',true);
	$tags2 = explode(",", $extra_tags);
	$ctags=array_keys(qa_db_single_select(qa_db_popular_tags_selectspec(0, QA_DB_RETRIEVE_COMPLETE_TAGS)));
	$out = array_diff($ctags, $tags1, $tags2);
	// Exclude any tags containing certain substrings
	$out = array_filter($out, function($tag) {
		return !qa_tag_review_is_exam_tag($tag);
	});
	return $out;
}


function qa_tag_review_call_openai($post_data, $is_category=null, $allow_new_tags=False, $detect_spam=false) {
	$apikey = qa_opt('openai_gemini_api_key');
	if (empty($apikey) && QA_MYSQL_TABLE_PREFIX !== 'qa_') {
		// network sites share the main site's key
		$apikey = qa_db_read_one_value(qa_db_query_raw("SELECT content FROM qa_options WHERE title='openai_gemini_api_key'"), true);
	}
	$url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode((string)$apikey);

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
	$cat_tags = array_filter($cat_tags, function ($t) { return !qa_tag_review_is_exam_tag($t); });
	$cat_tags_i = implode(",", $cat_tags);

	$prompt = "Question:\nTitle: $title\n Full Text: $content\nCurrent Tags: " . $tags;
	$data = [
		"model" => qa_opt('openai_model'),
		"messages" => [
			["role" => "system", "content" => "You are a helpful assistant who suggests appropriate comma separated topic tags for Q&A posts. Never suggest exam, paper, year, test-series or coaching tags (like gate2024, cat2019, isro2018). $prompt_text Try to include one from these tags if applicable: $cat_tags_i. Do not include any preceding #"],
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
			'header' => ["Content-Type: application/json"],
			'content' => json_encode([
				'systemInstruction' => ['parts' => [['text' => $data['messages'][0]['content']]]],
				'contents' => [['role' => 'user', 'parts' => [['text' => $data['messages'][1]['content']]]]],
				'generationConfig' => ['temperature' => 0.2, 'thinkingConfig' => ['thinkingBudget' => 0]],
			]),
			'timeout' => 30,
			'ignore_errors' => true,
		]
	];

	$context = stream_context_create($options);
	$result = $apikey ? @file_get_contents($url, false, $context) : false;
	if ($result !== false) {
		$response = json_decode($result, true);
		$content = $response['candidates'][0]['content']['parts'][0]['text'] ?? null;
		if ($content === null) {
			return null;
		}
		$content = preg_replace('/^\s*(suggested\s+)?tags?\s*:\s*/i', '', trim($content));
		if ($detect_spam && strtoupper(trim($content, " \t\n\r.")) === 'SPAM') {
			return 'SPAM';
		}
		$tags = array_filter(array_map(function ($t) {
			return trim(ltrim(trim($t), '#'));
		}, explode(',', $content)), 'strlen');
		// keep exam/paper tags only if the question already had them
		$existing = array_map('trim', explode(',', strtolower((string)$post_data['tags'])));
		$tags = array_filter($tags, function ($t) use ($existing) {
			return !qa_tag_review_is_exam_tag($t) || in_array(strtolower($t), $existing, true);
		});
		return implode(',', qa_tag_review_normalize($tags));
	}

	return null;
}

/** Lowercases, applies the site's tag renames (tagging-tools synonyms) and dedupes. */
function qa_tag_review_normalize(array $tags) {
	static $map = null;
	if ($map === null) {
		$map = [];
		$table = qa_db_add_table_prefix('tag_synonyms');
		if (qa_db_read_one_value(qa_db_query_sub('SHOW TABLES LIKE $', $table), true)) {
			foreach (qa_db_read_all_assoc(qa_db_query_sub('SELECT synonym, tag FROM ^tag_synonyms')) as $r)
				$map[strtolower($r['synonym'])] = strtolower($r['tag']);
		}
	}
	$out = [];
	foreach ($tags as $t) {
		$t = strtolower(trim($t));
		for ($i = 0; $i < 5 && isset($map[$t]) && $map[$t] !== $t; $i++)
			$t = $map[$t];
		if ($t !== '')
			$out[] = $t;
	}
	return array_values(array_unique($out));
}
