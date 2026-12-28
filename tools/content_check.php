<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * @file content_check.php
 * @brief Lists posts, comments, messages and signatures saved in the past that can run a script when they are displayed
 *
 * It does not change what it checks. Copy this file next to index.php, log in as the administrator and open it in the browser.
 * Delete it after the check. See content_check.md
 */
define('__XE__', TRUE);
if(!is_file(dirname(__FILE__) . '/config/config.inc.php'))
{
	exit('Copy content_check.php next to index.php of XE.');
}
require dirname(__FILE__) . '/config/config.inc.php';
require_once _XE_PATH_ . 'classes/security/EmbedFilter.class.php';

class ContentCheck
{
	/**
	 * XE and its addons replace these codes before a page is printed, wherever they are, even in an attribute or a comment.
	 * <embed> and <object> are replaced only for the administrator. See stripEmbedTagForAdmin()
	 */
	const REPLACED = '/editor_component\s*=|widget\s*=|member_[0-9]|<(?:style|link|meta|embed|object)|<!--#?Meta:/i';
	/**
	 * In an attribute, these can close the attribute when they are replaced
	 */
	const REPLACED_TAG = '/<(?:img|div|style|link|meta|embed|object)|<(?:a|span)[^>]*member_[0-9]|<!--#?Meta:/i';
	/**
	 * What follows these tags is not read in the same way by every browser
	 */
	const AMBIGUOUS = '/<(?:svg|math|select|template|noscript|frameset|plaintext)/i';
	const SPACE = " \t\r\n\f";

	var $kinds = array(
		'document' => '글',
		'comment' => '댓글',
		'message' => '쪽지',
		'signature' => '서명',
		'trash' => '휴지통',
	);
	var $tables = array(
		'document' => array('documents', 'document_srl'),
		'comment' => array('comments', 'comment_srl'),
		'message' => array('member_message', 'message_srl'),
		'trash' => array('trash', 'trash_srl'),
	);
	var $oDB;
	var $admins;

	function __construct()
	{
		$this->oDB = DB::getInstance();
		// With a prepared statement, an error while the rows are received is not reported
		$this->oDB->use_prepared_statements = 'N';
	}

	function select($columns, $table, $condition, $order = '', $count = 0)
	{
		$is_mssql = $count && stripos($this->oDB->db_type, 'mssql') === 0;
		$query = 'SELECT ' . ($is_mssql ? "TOP {$count} " : '') . "{$columns} FROM {$this->oDB->prefix}{$table} WHERE {$condition}";
		if($order) $query .= " ORDER BY {$order}";
		if($count && !$is_mssql) $query .= " LIMIT {$count}";

		$rows = $this->oDB->_fetch($this->oDB->_query($query));
		if($this->oDB->isError()) throw new Exception($this->oDB->getError()->getMessage());
		if(is_object($rows)) $rows = array($rows);
		return $rows ? $rows : array();
	}

	/**
	 * Count of the items, or the count of the folders for signatures
	 */
	function count($kind)
	{
		if($kind === 'signature') return 1000;
		$rows = $this->select('COUNT(*) AS cnt', $this->tables[$kind][0], '1 = 1');
		return (int)$rows[0]->cnt;
	}

	/**
	 * The number of the next item without reading its content, or null. The first folder of signatures is 0
	 */
	function getNextNumber($kind, $after)
	{
		if($kind === 'signature') return $after < 999 ? $after + 1 : null;
		list($table, $column) = $this->tables[$kind];
		$rows = $this->select("MIN({$column}) AS srl", $table, "{$column} > {$after}");
		return $rows[0]->srl ? (int)$rows[0]->srl : null;
	}

	/**
	 * Items after the number, in order. Each has srl, member_srl, date, place and contents
	 * @param int $count 0 for only the item that has the number
	 */
	function getItems($kind, $number, $count)
	{
		$items = array();
		$condition = ($count ? '> ' : '= ') . $number;
		if($kind === 'signature')
		{
			// Files stay after the member leaves, so read the folders. The first ones are 000 to 999
			$end = min(999, $number + $count);
			for($no = $count ? $number + 1 : $number; $no <= $end; $no++)
			{
				$item = $this->_item($no, 0, '', '');
				$item->files = $this->_getSignatures(sprintf('files/member_extra_info/signature/%03d', $no));
				$items[] = $item;
			}
			return $items;
		}

		if($kind === 'document')
		{
			$rows = $this->select('document_srl, module_srl, member_srl, regdate, content', 'documents', "document_srl {$condition}", 'document_srl', $count);
			$module_srls = $document_srls = array();
			foreach($rows as $row)
			{
				$items[$row->document_srl] = $this->_item($row->document_srl, $row->member_srl, $row->regdate, "?document_srl={$row->document_srl}", $row->content);
				$module_srls[(int)$row->module_srl] = $document_srls[] = (int)$row->document_srl;
			}
			if($items)
			{
				// Translations. The module makes the query use the index
				$condition = sprintf('var_idx = -2 AND module_srl IN (%s) AND document_srl IN (%s)', implode(',', array_keys($module_srls)), implode(',', $document_srls));
				foreach($this->select('document_srl, value', 'document_extra_vars', $condition) as $row)
				{
					$items[$row->document_srl]->contents[] = $row->value;
				}
			}
			return array_values($items);
		}

		if($kind === 'comment')
		{
			foreach($this->select('comment_srl, document_srl, member_srl, regdate, content', 'comments', "comment_srl {$condition}", 'comment_srl', $count) as $row)
			{
				$items[] = $this->_item($row->comment_srl, $row->member_srl, $row->regdate, "?document_srl={$row->document_srl}#comment_{$row->comment_srl}", $row->content);
			}
		}
		else if($kind === 'message')
		{
			foreach($this->select('message_srl, sender_srl, receiver_srl, message_type, regdate, content', 'member_message', "message_srl {$condition}", 'message_srl', $count) as $row)
			{
				$box = trim($row->message_type) === 'S' ? '보낸 쪽지함' : "회원 {$row->receiver_srl}의 받은 쪽지함";
				$items[] = $this->_item($row->message_srl, $row->sender_srl, $row->regdate, $box, $row->content);
			}
		}
		else if($kind === 'trash')
		{
			foreach($this->select('trash_srl, origin_module, regdate, serialized_object', 'trash', "trash_srl {$condition}", 'trash_srl', $count) as $row)
			{
				$object = @unserialize($row->serialized_object);
				if($object === false)
				{
					$items[] = $this->_item($row->trash_srl, 0, $row->regdate, '휴지통의 깨진 자료', $row->serialized_object);
					continue;
				}
				$object = (object)$object;
				$srl = isset($object->comment_srl) ? "댓글 {$object->comment_srl}" : "글 {$object->document_srl}";
				$items[] = $this->_item($row->trash_srl, $object->member_srl, $row->regdate, "휴지통의 {$srl}", $object->content);
			}
		}
		return $items;
	}

	function _item($srl, $member_srl, $date, $place, $content = '')
	{
		$item = new stdClass;
		$item->srl = (int)$srl;
		$item->member_srl = abs((int)$member_srl); // Negative in anonymous boards
		$item->date = $date ? substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2) : '';
		$item->place = $place;
		$item->contents = array($content);
		return $item;
	}

	function _getSignatures($dir)
	{
		$files = array();
		foreach($this->_readDir($dir) as $name)
		{
			if(preg_match('/^([0-9]+)\.signature\.php$/', $name, $match)) $files[$match[1]] = "{$dir}/{$name}";
			else if(preg_match('/^[0-9]{3}$/', $name)) $files += $this->_getSignatures("{$dir}/{$name}");
		}
		return $files;
	}

	/**
	 * Names in a folder of files. It is empty only if the folder above it does not have the folder
	 */
	function _readDir($dir)
	{
		$names = @scandir(_XE_PATH_ . $dir);
		if($names !== false) return $names;
		if($dir === 'files' || in_array(basename($dir), $this->_readDir(dirname($dir)))) throw new Exception("Cannot read {$dir}");
		return array();
	}

	/**
	 * Check some items and return the rows to show
	 */
	function check($kind, $items)
	{
		if($this->admins === null)
		{
			$this->admins = array();
			foreach($this->select('member_srl', 'member', "is_admin = 'Y'") as $row) $this->admins[$row->member_srl] = true;
		}

		$rows = array();
		foreach($items as $item)
		{
			if($kind === 'signature')
			{
				foreach($item->files as $member_srl => $file)
				{
					$content = @file_get_contents(_XE_PATH_ . $file);
					if($content === false) throw new Exception("Cannot read {$file}");
					$signature = $this->_item($member_srl, $member_srl, date('Ymd', filemtime(_XE_PATH_ . $file)), $file, $content);
					if($row = $this->_check($signature)) $rows[] = $row;
				}
			}
			else if($row = $this->_check($item))
			{
				// The administrator may write a script. Messages and signatures are always filtered
				if($kind !== 'message' && isset($this->admins[$item->member_srl])) $row['level'] = 'admin';
				$rows[] = $row;
			}
		}
		return $rows;
	}

	function _check($item)
	{
		$reasons = array();
		foreach($item->contents as $i => $content)
		{
			$found = $this->inspect($content);
			// The first one is the original, and the others are its translations
			if($found && !$reasons && $i) $item->place .= ' 번역';
			$reasons += $found;
		}
		if(!$reasons) return null;
		asort($reasons);

		return array(
			'level' => in_array('danger', $reasons) ? 'danger' : 'review',
			'srl' => $item->srl,
			'member_srl' => $item->member_srl,
			'date' => $item->date,
			'place' => $item->place,
			'reasons' => array_slice(array_keys($reasons), 0, 5),
		);
	}

	/**
	 * Find what runs or loads something in a content
	 * @return array reason => danger|review
	 */
	function inspect($content)
	{
		$reasons = array();
		if(strpos($content, '<') === false) return $reasons;

		$is_replaced = preg_match(self::REPLACED, $content);
		// Read a tag at every "<" if a replaced code can bring out a tag from an attribute or a comment
		$is_everywhere = $is_replaced || preg_match(self::AMBIGUOUS, $content);
		$tags = $this->getTags($content, $is_everywhere);
		// XE takes some of them out of the content, which joins the texts around them
		if($is_replaced) $tags = array_merge($tags, $this->getTags(preg_replace('@<style.*?</style>|<(?:link|meta)[^>]*>|<!--#?Meta:[^>]*-->@is', '', $content), true));

		if(preg_match('/<!--Meta:([^>]*)-->/i', $content, $match)) $this->_add($reasons, 'danger', '파일을 불러오는 주석', $match[1]);

		$this->_inspectTags($reasons, $tags, $is_replaced);
		unset($tags);

		// Nothing known brings out the others, but another addon may do
		if(!$is_everywhere)
		{
			$hidden = array();
			$this->_inspectTags($hidden, $this->getTags($content, true), false);
			foreach(array_diff_key($hidden, $reasons) as $reason => $level)
			{
				if($level === 'danger') $reasons["속성이나 주석에 숨은 {$reason}"] = 'review';
			}
		}
		return $reasons;
	}

	function _inspectTags(&$reasons, $tags, $is_replaced)
	{
		foreach($tags as $tag)
		{
			list($name, $attrs) = $tag;
			if($name === 'script') $this->_add($reasons, 'danger', 'script 태그', isset($attrs['src']) ? $attrs['src'] : '');
			// Scripts of the page would be loaded from the address
			else if($name === 'base') $this->_add($reasons, 'danger', 'base 태그', isset($attrs['href']) ? $attrs['href'] : '');
			else if(in_array($name, array('style', 'link', 'meta', 'form'))) $this->_add($reasons, 'review', "{$name} 태그", '');

			foreach($attrs as $attr => $value)
			{
				if($value === '') continue;
				if($is_replaced && preg_match(self::REPLACED_TAG, $value)) $this->_add($reasons, 'danger', "{$name}의 {$attr} 속성에 숨긴 태그", $value);
				if(preg_match('/^on[a-z]+$/', $attr))
				{
					if(!preg_match('/^\s*return\s+(?:true|false)[\s;]*$/i', $value)) $this->_add($reasons, 'danger', "{$name}의 {$attr}", $value);
				}
				else if($attr === 'srcdoc') $this->_add($reasons, 'danger', "{$name}의 srcdoc", $value);
				else if($attr === 'widget' && ($name === 'img' || $name === 'div')) $this->_add($reasons, 'danger', '위젯 실행', $value);
				else if(in_array($attr, array('href', 'src', 'link_url', 'action', 'formaction', 'data', 'xlink:href', 'srcset', 'background', 'poster', 'lowsrc', 'dynsrc', 'to', 'from', 'values')))
				{
					$this->_inspectUrl($reasons, $name, $attr, $value);
				}
			}
		}
	}

	function _inspectUrl(&$reasons, $name, $attr, $value)
	{
		$url = $this->decodeUrl($value);
		if(preg_match('/^(?:java|vb)script:/i', $url))
		{
			// A link that does nothing
			if(!preg_match('/^javascript:(?:void\(?0?\)?)?;*$/i', $url)) $this->_add($reasons, 'danger', "{$name}의 {$attr}", $url);
			return;
		}

		$host = preg_match('@^(?:https?:)?[/\\\\]{2}([^/\\\\?#]*)@i', $url, $match) ? $match[1] : '';
		// A copy of the site has another address than the one in the contents, so do not look at the address for these
		$is_own = strpos($url, 'files/attach/') !== false || ($host ? !strcasecmp($host, $_SERVER['HTTP_HOST']) : !preg_match('/^[a-z][a-z0-9+.-]*:/i', $url));
		if($name !== 'a' && $attr !== 'link_url' && preg_match('/[?&;]act=(?!procFileDownload)/i', $url)) $this->_add($reasons, 'review', "{$name}의 {$attr}에서 요청 보냄", $url);

		if($name === 'iframe' || $name === 'frame')
		{
			if($attr === 'src' && !EmbedFilter::getInstance()->isWhiteIframeDomain($url)) $this->_add($reasons, 'review', '허용 목록에 없는 iframe', $url);
		}
		// Old videos of other sites are common and do not run any more
		else if(($name === 'embed' && $attr === 'src' || $name === 'object' && $attr === 'data') && ($is_own || stripos($url, 'data:') === 0))
		{
			if(!preg_match('/\.(?:swf|flv|mp[34]|m4[av]|og[gv]|webm|wm[av]|asf|asx|avi|mov|mpe?g|wav|midi?)(?:[?#]|$)/i', $url)) $this->_add($reasons, 'review', "{$name}로 사이트 안의 파일을 엶", $url);
		}
	}

	function _add(&$reasons, $level, $label, $code)
	{
		$code = trim(preg_replace('/[^\x21-\x7E]+/', ' ', substr($code, 0, 300)));
		if(strlen($code) > 100) $code = substr($code, 0, 100) . '...';
		$reasons[$code === '' ? $label : "{$label}: {$code}"] = $level;
	}

	/**
	 * Read an address like a browser, which decodes the entities and skips the tabs and the line breaks
	 */
	function decodeUrl($value)
	{
		$value = preg_replace_callback('/&#(?:x([0-9a-f]+)|([0-9]+));?/i', array($this, '_decodeEntity'), $value);
		$value = str_ireplace(array('&colon;', '&tab;', '&newline;', '&lpar;', '&rpar;', '&amp;'), array(':', "\t", "\n", '(', ')', '&'), $value);
		return preg_replace('/^[\x00-\x20]+|[\t\r\n]+/', '', $value);
	}

	function _decodeEntity($match)
	{
		$code = $match[1] !== '' ? hexdec($match[1]) : (float)$match[2];
		return $code < 128 ? chr((int)$code) : '_';
	}

	/**
	 * Read the tags like the HTML parser of a browser
	 * @param string $html
	 * @param bool $everywhere Also read what looks like a tag in attributes, comments and texts such as xmp
	 * @return array array(tag name, array(attribute name => value)). Names are in lower case
	 */
	function getTags($html, $everywhere)
	{
		$tags = array();
		$length = strlen($html);
		$pos = 0;
		while($pos < $length && ($start = strpos($html, '<', $pos)) !== false)
		{
			$pos = $start + 1;
			if(!preg_match('@\G(?:(/?)([a-z][^ \t\r\n\f/>]*)|(!--)|[!?/])@i', $html, $match, 0, $pos)) continue;
			if(empty($match[2]))
			{
				if($everywhere) continue;
				// A comment, or another markup which ends at the first ">"
				$end = empty($match[3]) ? '@>@' : '@\G-?>|--!?>@';
				if(!preg_match($end, $html, $close, PREG_OFFSET_CAPTURE, $pos + strlen($match[0]))) break;
				$pos = $close[0][1] + strlen($close[0][0]);
				continue;
			}

			$name = strtolower($match[2]);
			$pos += strlen($match[0]);
			$attrs = $this->_getAttributes($html, $pos, $length);
			if(!$match[1]) $tags[] = array($name, $attrs);

			if($everywhere) $pos = $start + 1;
			else if(!$match[1] && in_array($name, array('xmp', 'textarea', 'title', 'style', 'script', 'iframe', 'noembed', 'noframes')))
			{
				// These have only a text until the end tag
				if($pos >= $length || !preg_match("@</{$name}(?=[ \t\r\n\f/>])@i", $html, $close, PREG_OFFSET_CAPTURE, $pos)) break;
				$pos = $close[0][1];
			}
		}
		return $tags;
	}

	function _getAttributes($html, &$pos, $length)
	{
		$attrs = array();
		while(true)
		{
			$pos += strspn($html, self::SPACE . '/', $pos);
			if($pos >= $length) break;
			if($html[$pos] === '>')
			{
				$pos++;
				break;
			}

			// "=" may be the first letter of a name
			$size = 1 + ($pos + 1 < $length ? strcspn($html, self::SPACE . '/>=', $pos + 1) : 0);
			$name = strtolower(substr($html, $pos, $size));
			$pos += $size;
			$value = '';

			$equal = $pos + ($pos < $length ? strspn($html, self::SPACE, $pos) : 0);
			if($equal < $length && $html[$equal] === '=')
			{
				$pos = $equal + 1;
				if($pos < $length) $pos += strspn($html, self::SPACE, $pos);
				$quote = $pos < $length ? $html[$pos] : '';
				if($quote === '"' || $quote === "'")
				{
					$end = $pos + 1 < $length ? strpos($html, $quote, $pos + 1) : false;
					if($end === false) $end = $length;
					$value = (string)substr($html, $pos + 1, $end - $pos - 1);
					$pos = $end + 1;
				}
				else if($pos < $length)
				{
					$size = strcspn($html, self::SPACE . '>', $pos);
					$value = (string)substr($html, $pos, $size);
					$pos += $size;
				}
			}
			// A browser uses the first one
			if(!isset($attrs[$name])) $attrs[$name] = $value;
			if($pos >= $length) break;
		}
		return $attrs;
	}
}

// The automatic login writes login records and may send a message, which is one of the things to check
unset($_COOKIE['xeak']);
$oContext = Context::getInstance();
$oContext->init();

$logged_info = Context::get('logged_info');
if(!Context::isInstalled() || !Context::get('is_logged') || $logged_info->is_admin !== 'Y' || (isset($_SESSION['denied_admin']) && $_SESSION['denied_admin'] === 'Y'))
{
	header('HTTP/1.1 403 Forbidden');
	header('Content-Type: text/html; charset=UTF-8');
	exit('최고 관리자로 로그인한 뒤 다시 여세요.');
}
// Other pages of the administrator would wait for the session
session_write_close();
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

$oCheck = new ContentCheck();
if(isset($_GET['kind']))
{
	// One line for some items, so that the lines before an error are not lost
	header('Content-Type: text/plain; charset=UTF-8');
	$kind = $_GET['kind'];
	if(!isset($oCheck->kinds[$kind])) exit;
	// Only the item that has the number
	if(isset($_GET['number']))
	{
		$items = $oCheck->getItems($kind, (int)$_GET['number'], 0);
		exit(json_encode(array('count' => count($items), 'rows' => $oCheck->check($kind, $items))) . "\n");
	}

	$after = (int)$_GET['after'];
	if(!empty($_GET['find'])) exit(json_encode(array('number' => $oCheck->getNextNumber($kind, $after))) . "\n");

	$start = microtime(true);
	do
	{
		$items = $oCheck->getItems($kind, $after, 20);
		if($items)
		{
			$last = end($items);
			$after = $last->srl;
		}
		echo json_encode(array('after' => $after, 'count' => count($items), 'rows' => $oCheck->check($kind, $items))), "\n";
		flush();
	}
	while($items && microtime(true) - $start < 3);
	exit;
}

header('Content-Type: text/html; charset=UTF-8');
$counts = array();
foreach($oCheck->kinds as $kind => $label) $counts[] = array($kind, $label, $oCheck->count($kind));
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>저장된 글 점검</title>
<style>
body{max-width:1080px;margin:0 auto;padding:32px 20px 64px;font:15px/1.6 -apple-system,"Apple SD Gothic Neo","Malgun Gothic",sans-serif;color:#222;background:#fff}
h1{margin:0 0 8px;font-size:24px}
h2{margin:36px 0 4px;font-size:18px}
p{margin:4px 0 12px}
.notice{padding:10px 14px;border-left:3px solid #d98200;background:#fff7e8}
.scroll{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums}
th,td{padding:7px 10px;border-bottom:1px solid #e3e3e3;text-align:left;vertical-align:top}
th{font-weight:600;color:#555;white-space:nowrap}
.num{text-align:right;white-space:nowrap}
.place,.date,td:first-child{white-space:nowrap}
.reason div{font-family:Menlo,Consolas,monospace;font-size:13px;word-break:break-all}
button{padding:8px 18px;border:0;border-radius:4px;background:#1f5fbf;color:#fff;font:inherit;cursor:pointer}
button:disabled{background:#9aa7b8;cursor:default}
#state{margin-left:10px}
</style>
</head>
<body>
<h1>저장된 글 점검</h1>
<p>예전에 저장된 글, 댓글, 쪽지, 서명, 휴지통에서 화면에 나올 때 스크립트가 실행될 수 있는 것을 찾습니다. 이 자료를 고치거나 지우지 않습니다. 사이트에 접속하는 것이므로 세션 같은 통상 기록은 남을 수 있습니다.</p>
<?php if(version_compare(__XE_VERSION__, '1.11.8', '<')) { ?>
<p class="notice">이 사이트는 XE <?php echo htmlspecialchars(__XE_VERSION__) ?>입니다. 1.11.8로 올린 뒤 점검하세요. 그 전에는 점검한 뒤에도 같은 글이 다시 저장될 수 있습니다.</p>
<?php } ?>
<p><button type="button" id="start">점검 시작</button><span id="state" role="status">끝날 때까지 이 창을 닫지 마세요.</span></p>
<div class="scroll"><table>
<thead><tr><th>종류</th><th class="num">전체</th><th class="num">검사함</th><th class="num">위험</th><th class="num">확인 필요</th><th class="num">최고 관리자 글</th><th class="num">미검사</th></tr></thead>
<tbody id="summary"></tbody>
</table></div>
<p>서명은 폴더 단위로 셉니다. 서명 하나가 아니라 폴더 하나가 1입니다. 외부 모듈의 자료, 위젯, 레이아웃, 첨부파일은 점검하지 않으므로 위험이 0이어도 사이트 전체가 안전하다는 뜻은 아닙니다.</p>
<div id="result" hidden>
<p class="notice">아래 글을 브라우저에서 열지 마세요. 여는 순간 스크립트가 실행될 수 있습니다. 내용은 DB에서 글자로 확인하세요.</p>
</div>
<script>
(function() {
	var kinds = <?php echo json_encode($counts) ?>;
	var levels = {
		danger: ['위험', '글을 보거나 누르면 스크립트가 실행될 수 있습니다.'],
		review: ['확인 필요', '바로 실행되지는 않지만 회원 글에는 허용하지 않는 코드입니다. 다른 곳에서 옮겨 온 옛 글이면 정상일 수 있습니다.'],
		admin: ['최고 관리자가 쓴 글', '최고 관리자는 스크립트를 쓸 수 있으므로 정상일 수 있습니다. 직접 넣은 코드인지 확인하세요.'],
		failed: ['미검사', '서버 오류나 시간 초과로 읽지 못해 검사하지 않은 항목입니다. 문제가 있다는 뜻이 아닙니다. DB에서 직접 확인하세요. 서명은 위치에 나온 폴더 아래 전체를 확인해야 합니다.']
	};
	var button = document.getElementById('start'), state = document.getElementById('state');
	var counts = {}, cells = {}, bodies = {};
	// Read many items after a number. After an error, read this many items one by one. "target" is the one to read
	var current = 0, after = 0, singles = 0, target = null;

	function add(parent, tag, text, className) {
		var element = document.createElement(tag);
		if(text !== undefined) element.textContent = text;
		if(className) element.className = className;
		parent.appendChild(element);
		return element;
	}
	function isFolder(level) {
		return kinds[current][0] === 'signature' && (level === 'checked' || level === 'failed');
	}
	function count(level, amount) {
		var kind = kinds[current][0];
		counts[kind][level] += amount;
		cells[kind][level].textContent = (isFolder(level) ? '폴더 ' : '') + counts[kind][level];
	}
	function show(level, row) {
		count(level, 1);
		document.getElementById('result').hidden = false;
		var tr = add(bodies[level], 'tr');
		add(tr, 'td', kinds[current][1]);
		add(tr, 'td', row.srl, 'num');
		add(tr, 'td', row.member_srl || '비회원', 'num');
		add(tr, 'td', row.date, 'date');
		add(tr, 'td', row.place, 'place');
		var td = add(tr, 'td', undefined, 'reason');
		for(var i = 0; i < row.reasons.length; i++) add(td, 'div', row.reasons[i]);
		bodies[level].parentNode.parentNode.parentNode.hidden = false;
	}
	function folder(number) {
		return ('00' + number).slice(-3);
	}
	function read(line) {
		count('checked', line.count);
		for(var i = 0; i < line.rows.length; i++) show(line.rows[i].level, line.rows[i]);
	}
	function fail(number) {
		var is_folder = isFolder('failed');
		show('failed', {srl: is_folder ? folder(number) : number, member_srl: '-', date: '', place: is_folder ? 'files/member_extra_info/signature/' + folder(number) + ' 아래 전체' : '', reasons: []});
	}
	// What could not be read, and what is not read yet
	function getUnchecked() {
		var list = [], i, kind;
		for(i = 0; i < kinds.length; i++) {
			kind = kinds[i];
			if(counts[kind[0]].failed) list.push(kind[1] + (kind[0] === 'signature' ? ' 폴더 ' : ' ') + counts[kind[0]].failed + '개(아래 목록)');
		}
		for(i = current; i < kinds.length; i++) {
			kind = kinds[i];
			if(i > current || after === getFirst()) list.push(kind[1] + ' 전체');
			else if(kind[0] === 'signature') list.push('서명 폴더 ' + folder(after + 1) + '부터 끝까지');
			else list.push(kind[1] + ' ' + after + '번 다음부터 끝까지');
		}
		return list.join(', ');
	}
	function getFirst() {
		// The folders of signatures are from 000
		return kinds[current][0] === 'signature' ? -1 : 0;
	}
	function stop(message) {
		state.textContent = message + ' 일부 미검사: ' + getUnchecked();
		button.textContent = '이어서 점검';
		button.disabled = false;
	}
	function end() {
		current++;
		singles = 0;
		if(current < kinds.length) {
			after = getFirst();
			return next();
		}
		var unchecked = getUnchecked();
		state.textContent = unchecked ? '끝까지 읽었지만 일부 미검사가 있습니다: ' + unchecked : '점검이 끝났습니다. 미검사 항목이 없습니다.';
	}
	// Call back with the lines before an error, or an empty array
	function request(query, callback) {
		var xhr = new XMLHttpRequest();
		xhr.open('GET', '?kind=' + kinds[current][0] + '&' + query);
		xhr.timeout = 120000;
		xhr.onload = xhr.onerror = xhr.ontimeout = function() {
			if(xhr.status === 403) return stop('로그인이 풀려 멈췄습니다. 다른 창에서 최고 관리자로 로그인한 뒤 이어서 점검하세요.');
			var received = (xhr.responseText || '').split('\n'), lines = [];
			for(var i = 0; i < received.length - 1; i++) {
				try { lines.push(JSON.parse(received[i])); } catch(e) { break; }
			}
			callback(lines);
		};
		state.textContent = kinds[current][1] + ' 점검 중';
		xhr.send();
	}
	function next() {
		// The last folder of signatures
		if(kinds[current][0] === 'signature' && after === 999) end();
		else if(target !== null) readTarget();
		else if(singles) findTarget();
		else readMany();
	}
	function readMany() {
		request('after=' + after, function(lines) {
			for(var i = 0; i < lines.length; i++) {
				if(!lines[i].count) return end();
				read(lines[i]);
				after = lines[i].after;
			}
			if(!lines.length) singles = 20;
			next();
		});
	}
	function findTarget() {
		request('find=1&after=' + after, function(lines) {
			if(!lines.length) return stop('응답이 없어 멈췄습니다.');
			if(lines[0].number === null) return end();
			target = lines[0].number;
			next();
		});
	}
	function readTarget() {
		request('number=' + target, function(lines) {
			if(lines.length) {
				read(lines[0]);
				singles--;
				after = target;
				target = null;
				return next();
			}
			// It is the item that makes the error only if the server still answers
			request('find=1&after=' + target, function(lines) {
				if(!lines.length) return stop('응답이 없어 멈췄습니다.');
				fail(target);
				singles = 0;
				after = target;
				target = null;
				next();
			});
		});
	}

	for(var i = 0; i < kinds.length; i++) {
		var tr = add(document.getElementById('summary'), 'tr'), columns = ['checked', 'danger', 'review', 'admin', 'failed'];
		add(tr, 'td', kinds[i][1]);
		add(tr, 'td', kinds[i][0] === 'signature' ? '폴더 1000' : kinds[i][2], 'num');
		cells[kinds[i][0]] = {};
		counts[kinds[i][0]] = {};
		for(var j = 0; j < columns.length; j++) {
			cells[kinds[i][0]][columns[j]] = add(tr, 'td', 0, 'num');
			counts[kinds[i][0]][columns[j]] = 0;
		}
	}
	for(var level in levels) {
		var section = add(document.getElementById('result'), 'section');
		section.hidden = true;
		add(section, 'h2', levels[level][0]);
		add(section, 'p', levels[level][1]);
		var table = add(add(section, 'div', undefined, 'scroll'), 'table'), head = add(add(table, 'thead'), 'tr');
		var titles = ['종류', '번호', '작성자 번호', '작성일', '위치', '이유'];
		for(var k = 0; k < titles.length; k++) add(head, 'th', titles[k], k === 1 || k === 2 ? 'num' : '');
		bodies[level] = add(table, 'tbody');
	}
	button.onclick = function() {
		button.disabled = true;
		next();
	};
})();
</script>
</body>
</html>
