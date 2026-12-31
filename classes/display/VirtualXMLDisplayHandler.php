<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

class VirtualXMLDisplayHandler
{
	/**
	 * Produce virtualXML compliant content given a module object.\n
	 * @param ModuleObject $oModule the module object
	 * @return string
	 */
	function toDoc(&$oModule)
	{
		$error = $oModule->getError();
		$message = $oModule->getMessage();
		$redirect_url = $oModule->get('redirect_url');
		$request_uri = Context::get('xeRequestURI');
		$request_url = Context::getRequestUri();
		$output = new stdClass();

		if(substr_compare($request_url, '/', -1) !== 0)
		{
			$request_url .= '/';
		}

		if($error === 0)
		{
			if($message != 'success') $output->message = $message;

			$output->url = ($redirect_url) ? $redirect_url : $request_uri;

			// xeRequestURI comes from the request. Anyone can write it in a link
			if(!$redirect_url && $request_uri && !$this->_isSiteUrl($request_uri)) $output->url = $request_url;
		}
		else
		{
			if($message != 'fail') $output->message = $message;
		}

		// The values are printed inside a script element
		$json_option = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

		$html = array();
		$html[] = '<!DOCTYPE html><html><head><title>Moved...</title><meta charset="utf-8" /><script>';

		if($output->message)
		{
			$html[] = 'alert(' . json_encode($output->message, $json_option) . ');';
		}

		if($output->url)
		{
			$url = json_encode(preg_replace('/#(.+)$/i', '', $output->url), $json_option);
			$html[] = 'var win = (window.opener) ? window.opener : window.parent;';
			$html[] = 'win.location.href = ' . $url;
			$html[] = 'if(window.opener) self.close();';
		}

		$html[] = '</script></head></html>';

		return join(PHP_EOL, $html);
	}

	/**
	 * Check whether the address sent as xeRequestURI is a page of this site
	 * @param string $url location.href of the page which has sent the request
	 * @return bool
	 */
	private function _isSiteUrl($url)
	{
		$host = Security::getHostOfUrl($url);
		if(!$host)
		{
			return $host === NULL;
		}

		$site_module_info = Context::get('site_module_info');
		$site_urls = array(Context::getRequestUri(), Context::getDefaultUrl());
		if($site_module_info->domain)
		{
			// The host may have no dot like an ID. Such a site sends comments to the default URL with vid if SSL is optional
			$site_urls[] = 'http://' . preg_replace('@^https?://@i', '', $site_module_info->domain);
		}
		foreach($site_urls as $site_url)
		{
			if($host === Security::getHostOfUrl($site_url))
			{
				return TRUE;
			}
		}
		return FALSE;
	}

}
/* End of file VirtualXMLDisplayHandler.class.php */
/* Location: ./classes/display/VirtualXMLDisplayHandler.class.php */
