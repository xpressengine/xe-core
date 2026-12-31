<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * @class  pageView
 * @author XEHub (developers@xpressengine.com)
 * @brief page view class of the module
 */
class pageView extends page
{
	var $module_srl = 0;
	var $list_count = 20;
	var $page_count = 10;
	var $cache_file;
	var $interval;
	var $path;

	/**
	 * @brief Initialization
	 */
	function init()
	{
		// Get a template path (page in the administrative template tpl putting together)
		$this->setTemplatePath($this->module_path.'tpl');

		switch($this->module_info->page_type)
		{
			case 'WIDGET' :
				{
					$this->cache_file = sprintf("%sfiles/cache/page/%d.%s.%s.cache.php", _XE_PATH_, $this->module_info->module_srl, Context::getLangType(), Context::getSslStatus());
					$this->interval = (int)($this->module_info->page_caching_interval);
					break;
				}
			case 'OUTSIDE' :
				{
					$this->cache_file = sprintf("%sfiles/cache/opage/%d.%s.cache.php", _XE_PATH_, $this->module_info->module_srl, Context::getSslStatus());
					$this->interval = (int)($this->module_info->page_caching_interval);
					$this->path = $this->_getStoredPath('path');
					break;
				}
		}
	}

	/**
	 * @brief The path in the settings of the page. $this->module_info can also have skin settings and settings of other modules with the same name,
	 * and those can be saved by anyone who manages the module
	 */
	protected function _getStoredPath($name)
	{
		$oModuleModel = getModel('module');
		$module_info = $oModuleModel->getModuleInfoByModuleSrl($this->module_info->module_srl);
		if($module_info->module != 'page' || $module_info->page_type != 'OUTSIDE') return '';
		return $module_info->{$name};
	}

	/**
	 * @brief General request output
	 */
	function dispPageIndex()
	{
		// Variables used in the template Context:: set()
		if($this->module_srl) Context::set('module_srl',$this->module_srl);

		$page_type_name = strtolower($this->module_info->page_type);
		$method = '_get' . ucfirst($page_type_name) . 'Content';
		if(method_exists($this, $method)) $page_content = $this->{$method}();
		else return new BaseObject(-1, sprintf('%s method is not exists', $method));

		Context::set('module_info', $this->module_info);
		Context::set('page_content', $page_content);

		$this->setTemplateFile('content');
	}

	function _getWidgetContent()
	{
		if($this->interval>0)
		{
			if(!file_exists($this->cache_file)) $mtime = 0;
			else $mtime = filemtime($this->cache_file);

			if($mtime + $this->interval*60 > $_SERVER['REQUEST_TIME'])
			{
				$page_content = FileHandler::readFile($this->cache_file); 
				$page_content = preg_replace('@<\!--#Meta:@', '<!--Meta:', $page_content);
			}
			else
			{
				$oWidgetController = getController('widget');
				$page_content = $oWidgetController->transWidgetCodeForPageCache($this->module_info->content, $this->module_info->module_srl);
				FileHandler::writeFile($this->cache_file, $page_content);
			}
		}
		else
		{
			if(file_exists($this->cache_file)) FileHandler::removeFile($this->cache_file);
			$page_content = $this->module_info->content;
		}
		return $page_content;
	}

	function _getArticleContent()
	{
		$oTemplate = &TemplateHandler::getInstance();

		$oDocumentModel = getModel('document');
		$oDocument = $oDocumentModel->getDocument(0, true);

		if($this->module_info->document_srl)
		{
			$document_srl = $this->module_info->document_srl;
			$oDocument->setDocument($document_srl);
			if(!$this->isReadableArticle($oDocument)) return Context::getLang('msg_not_permitted');
			Context::set('document_srl', $document_srl);
		}
		Context::set('oDocument', $oDocument);

		if ($this->module_info->skin)
		{
			$templatePath = (sprintf($this->module_path.'skins/%s', $this->module_info->skin));
		}
		else
		{
			$templatePath = ($this->module_path.'skins/default');
		}

		$page_content = $oTemplate->compile($templatePath, 'content');

		return $page_content;
	}

	function _getOutsideContent()
	{
		// check if it is http or internal file
		if($this->path)
		{
			if(preg_match("/^([a-z]+):\/\//i",$this->path)) $content = $this->getHtmlPage($this->path, $this->interval, $this->cache_file);
			else $content = $this->executeFile($this->path, $this->interval, $this->cache_file);
		}

		return $content;
	}

	/**
	 * @brief Save the file and return if a file is requested by http
	 */
	function getHtmlPage($path, $caching_interval, $cache_file)
	{
		// Only reuse a successful response for this exact source and page variant.
		$cache_file = FileHandler::getRealPath($cache_file);
		$directory = dirname($cache_file);
		$slot = basename($cache_file, '.cache.php');
		$cache_file = $directory . '/' . $slot . '.remote.' . hash('sha256', $path) . '.cache.php';
		$content = $this->readRemotePage($cache_file, $caching_interval);

		if($content === FALSE)
		{
			// A single writer per page variant. Never wait for another HTTP request.
			$lock = FileHandler::makeDir($directory) ? @fopen($directory . '/remote.' . $slot . '.lock', 'c') : FALSE;
			$busy = 0;
			$writer = $lock && @flock($lock, LOCK_EX | LOCK_NB, $busy);
			if($writer || $busy)
			{
				// Recheck freshness after locking. Only a competing reader may reuse expired content here.
				FileHandler::clearStatCache($cache_file);
				$content = $this->readRemotePage($cache_file, $caching_interval, $busy);
			}
			if($content === FALSE)
			{
				$content = FileHandler::getRemoteResource($path);
				if(!is_string($content))
				{
					$content = $this->readRemotePage($cache_file, $caching_interval, TRUE);
				}
				elseif($writer)
				{
					$this->savePageCache($cache_file, $content);
				}
			}
			if($lock)
			{
				fclose($lock);
			}
			if($content === FALSE)
			{
				return htmlspecialchars(Context::getLang('msg_external_page_unavailable'), ENT_COMPAT, 'UTF-8');
			}
		}

		// Create opage controller
		$oPageController = getController('page');
		// change url of image, css, javascript and so on if the page is from external server
		$content = $oPageController->replaceSrc($content, $path);

		// Change the document to utf-8 format
		$buff = new stdClass;
		$buff->content = $content;
		$buff = Context::convertEncoding($buff);
		$content = $buff->content;
		// Extract a title
		$title = $oPageController->getTitle($content);
		if($title) Context::setBrowserTitle($title);
		// Extract header script
		$head_script = $oPageController->getHeadScript($content);
		if($head_script) Context::addHtmlHeader($head_script);
		// Extract content from the body
		$body_script = $oPageController->getBodyScript($content);
		if(!$body_script) $body_script = $content;

		return $content;
	}

	/**
	 * Read a successful response for this source only when caching is enabled.
	 */
	private function readRemotePage($cache_file, $caching_interval, $allow_expired = FALSE)
	{
		if($caching_interval <= 0 || !is_file($cache_file))
		{
			return FALSE;
		}
		if(!$allow_expired && @filemtime($cache_file) + $caching_interval * 60 <= $_SERVER['REQUEST_TIME'])
		{
			return FALSE;
		}
		return @file_get_contents($cache_file);
	}

	/**
	 * Replace the previous response only after a complete write on the same filesystem.
	 */
	private function savePageCache($cache_file, $content)
	{
		$directory = dirname($cache_file);
		$temp = @tempnam($directory, 'opage');
		if($temp === FALSE)
		{
			return;
		}

		// tempnam() can fall back to the system temporary directory.
		if(realpath(dirname($temp)) !== realpath($directory)
			|| @file_put_contents($temp, $content) !== strlen($content)
			|| !@chmod($temp, 0644)
			|| !FileHandler::rename($temp, $cache_file))
		{
			FileHandler::removeFile($temp);
		}
	}

	/**
	 * Only the selected, PHP-free HTML source can be an XE template.
	 * A script's output is already rendered, including on cache hits.
	 */
	function executeFile($target_file, $caching_interval, $cache_file)
	{
		$source = FileHandler::getRealPath($target_file);
		if(!is_file($source) || !is_readable($source))
		{
			return;
		}

		if($this->isLocalTemplate($source))
		{
			$oTemplate = &TemplateHandler::getInstance();
			$content = $oTemplate->compile(dirname($source), basename($source));
		}
		else
		{
			$content = $this->getLocalOutput($source, $caching_interval, $cache_file);
		}

		// Keep image, link and stylesheet paths relative to the selected file.
		$this->path = str_replace('\\', '/', realpath(dirname($source))) . '/';
		$content = preg_replace_callback('/(target=|src=|href=|url\()("|\')?([^"\'\)]+)("|\'\))?/is',array($this,'_replacePath'),$content);
		return preg_replace_callback('/(<!--%import\()(")([^"]+)(")/is',array($this,'_replacePath'),$content);
	}

	private function isLocalTemplate($source)
	{
		if(!preg_match('/\.html?$/i', $source))
		{
			return FALSE;
		}

		$html = @file_get_contents($source);
		if($html === FALSE)
		{
			return FALSE;
		}
		// Plain HTML needs no lexer. PHP 5 can also use ASP or script tags.
		if(strpos($html, '<?') === FALSE && strpos($html, '<%') === FALSE && stripos($html, '<script') === FALSE)
		{
			return TRUE;
		}

		if(function_exists('token_get_all'))
		{
			$tokens = token_get_all($html);
			return count($tokens) === 1 && $tokens[0][0] === T_INLINE_HTML;
		}

		// On hosts without the tokenizer, treat ambiguous files as scripts.
		return FALSE;
	}

	private function getLocalOutput($source, $caching_interval, $cache_file)
	{
		if($caching_interval < 1)
		{
			return $this->renderLocalFile($source);
		}

		// Do not reuse the old compiled page or a different source's output.
		$cache_file = FileHandler::getRealPath($cache_file);
		$directory = dirname($cache_file);
		$slot = basename($cache_file, '.cache.php');
		$file = $directory . '/' . $slot . '.local.' . hash('sha256', $source) . '.cache.php';
		// Keep cached bytes inert even when served by a PHP handler.
		$header = '<?php exit; ?>';
		if(is_file($file) && filemtime($file) >= filemtime($source)
			&& filemtime($file) + $caching_interval * 60 > $_SERVER['REQUEST_TIME'])
		{
			$data = @file_get_contents($file);
			if($data !== FALSE && strncmp($data, $header, strlen($header)) === 0)
			{
				$content = base64_decode(substr($data, strlen($header)), TRUE);
				if($content !== FALSE)
				{
					return $content;
				}
			}
		}

		$content = $this->renderLocalFile($source);
		if(FileHandler::makeDir($directory))
		{
			$this->savePageCache($file, $header . base64_encode($content));
		}
		return $content;
	}

	private function renderLocalFile($target_file)
	{
		ob_start();
		include($target_file);
		return ob_get_clean();
	}

	function _replacePath($matches)
	{
		$val = trim($matches[3]);
		// Pass if the path is external or starts with /, #, { characters
		// /=absolute path, #=hash in a page, {=Template syntax
		if(strpos($val, '.') === FALSE || preg_match('@^((?:http|https|ftp|telnet|mms)://|(?:mailto|javascript):|[/#{])@i',$val))
		{
				return $matches[0];
			// In case of  .. , get a path
		}
		else if(strncasecmp('..', $val, 2) === 0)
		{
			$p = Context::pathToUrl($this->path);
			return sprintf("%s%s%s%s",$matches[1],$matches[2],$p.$val,$matches[4]);
		}

		if(strncasecmp('..', $val, 2) === 0) $val = substr($val,2);
		$p = Context::pathToUrl($this->path);
		$path = sprintf("%s%s%s%s",$matches[1],$matches[2],$p.$val,$matches[4]);

		return $path;
	}
}
/* End of file page.view.php */
/* Location: ./modules/page/page.view.php */
