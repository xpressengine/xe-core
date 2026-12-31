<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

class Purifier
{

	private $_cacheDir;
	private $_settings;
	private $_htmlPurifier;

	/**
	 * Attributes which the default editor components save, except the standard ones of HTML.
	 * Raise HTML.DefinitionRev in _createPurifier() when this list changes.
	 */
	private $_componentAttrs = array(
		'editor_component' => 'CDATA',
		'data-file-srl' => 'CDATA',
		// image_link
		'link_url' => 'URI',
		'open_window' => 'CDATA',
		'margin' => 'CDATA',
		// image_gallery
		'gallery_style' => 'CDATA',
		'gallery_align' => 'CDATA',
		'border_thickness' => 'CDATA',
		'border_color' => 'CDATA',
		'bg_color' => 'CDATA',
		'images_list' => 'CDATA',
		// poll_maker
		'poll_srl' => 'CDATA',
		'skin' => 'CDATA',
	);

	public function __construct()
	{
		$this->_checkCacheDir();

		// purifier setting
		require_once _XE_PATH_ . 'classes/security/htmlpurifier/library/HTMLPurifier.auto.php';
		require_once 'HTMLPurifier.func.php';

		$this->_settings = array(
			'HTML.TidyLevel' => 'light',
			'Output.FlashCompat' => TRUE,
			'HTML.SafeObject' => TRUE,
			'HTML.SafeEmbed' => TRUE,
			'HTML.SafeIframe' => TRUE,
			'URI.SafeIframeRegexp' => $this->_getWhiteDomainRegx(),
			'Cache.SerializerPath' => $this->_cacheDir,
			'Attr.AllowedFrameTargets' => array('_blank'),
			// @see https://github.com/xpressengine/xe-core/issues/2138
			'Attr.IDPrefix' => 'user_content_',
		);
	}

	public function getInstance()
	{
		if(!isset($GLOBALS['__PURIFIER_INSTANCE__']))
		{
			$GLOBALS['__PURIFIER_INSTANCE__'] = new Purifier();
		}
		return $GLOBALS['__PURIFIER_INSTANCE__'];
	}

	public function setConfig($name, $value)
	{
		if(isset($this->_settings[$name]) && $this->_settings[$name] === $value) return;

		// HTMLPurifier keeps using some of the old values after a change. Create it again
		$this->_settings[$name] = $value;
		$this->_htmlPurifier = NULL;
	}

	private function _getPurifier()
	{
		if(!$this->_htmlPurifier)
		{
			$this->_htmlPurifier = $this->_createPurifier();
		}
		return $this->_htmlPurifier;
	}

	private function _createPurifier($externalAttrs = array())
	{
		$config = HTMLPurifier_Config::createDefault();
		foreach($this->_settings as $name => $value)
		{
			$config->set($name, $value);
		}

		if($externalAttrs)
		{
			// The names come from the content. Do not save a cache file for each of them
			$definition = $config->getHTMLDefinition(TRUE);
		}
		else
		{
			// NULL if the definition is in the cache already
			$config->set('HTML.DefinitionID', 'xe');
			$config->set('HTML.DefinitionRev', 1);
			$definition = $config->maybeGetRawHTMLDefinition();
		}

		if($definition)
		{
			$definition->addAttribute('iframe', 'allowfullscreen', 'Text');
			foreach(array('img', 'div') as $tag)
			{
				$attrs = isset($externalAttrs[$tag]) ? $externalAttrs[$tag] : array();
				foreach($this->_componentAttrs + $attrs as $name => $type)
				{
					$definition->addAttribute($tag, $name, $type);
				}
			}
		}

		return new HTMLPurifier($config);
	}

	/**
	 * Search attributes of the installed editor components other than the default ones.
	 * XE does not know their names in advance.
	 * @param string $content
	 * @return array tag => array(name => type)
	 */
	private function _searchExternalAttrs($content)
	{
		$attrs = array();
		if(!preg_match_all('/<(div|img)\s[^>]*?\beditor_component="([a-z0-9_-]+)"[^>]*>/i', $content, $m, PREG_SET_ORDER)) return $attrs;

		foreach($m as $match)
		{
			$tag = strtolower($match[1]);
			$component = $match[2];
			if(in_array($component, array('emoticon', 'image_gallery', 'image_link', 'poll_maker'))) continue;
			if(!file_exists(_XE_PATH_ . "modules/editor/components/{$component}/{$component}.class.php")) continue;

			$info = $this->_getPurifier()->config->getHTMLDefinition()->info;
			preg_match_all('/([a-z0-9_-]+)="/i', $match[0], $names);
			foreach($names[1] as $name)
			{
				$name = strtolower($name);
				// Event handlers, directives of frontend libraries, widgets and requests which are not checked like src
				if(preg_match('/^(?:on|widget$|srcset$|(?!data-).*-)/', $name)) continue;
				// HTMLPurifier checks the values of the attributes it knows
				if(isset($info[$tag]->attr[$name])) continue;
				$attrs[$tag][$name] = 'CDATA';
				// Check src, width and others in div like those in img
				if(isset($info['img']->attr[$name]))
				{
					$attrs[$tag][$name] = clone $info['img']->attr[$name];
					$attrs[$tag][$name]->required = FALSE;
				}
			}
		}
		return $attrs;
	}

	private function _getWhiteDomainRegx()
	{
		$oEmbedFilter = EmbedFilter::getInstance();
		$whiteIframeUrlList = $oEmbedFilter->getWhiteIframeUrlList();

		$whiteDomain = array();
		foreach($whiteIframeUrlList as $value)
		{
			$whiteDomain[] = preg_quote($value, '%');
		}

		$whiteDomainRegex = '%^(' . implode('|', $whiteDomain) . ')%';

		return $whiteDomainRegex;
	}

	private function _checkCacheDir()
	{
		// check htmlpurifier cache directory
		$this->_cacheDir = _XE_PATH_ . 'files/cache/htmlpurifier';
		FileHandler::makeDir($this->_cacheDir);
	}

	public function purify(&$content)
	{
		$externalAttrs = $this->_searchExternalAttrs($content);
		$oPurifier = $externalAttrs ? $this->_createPurifier($externalAttrs) : $this->_getPurifier();

		$content = $oPurifier->purify($content);
	}

}
/* End of file : Purifier.class.php */
/* Location: ./classes/security/Purifier.class.php */
