<?php
/**
 * @copyright Rhymix Developers and Contributors
 * @link https://github.com/rhymix/rhymix
 */
class UploadFileFilter
{
	/**
	 * Generic checker
	 *
	 * @param string $file
	 * @param string $filename
	 * @return bool
	 */
	public static function check($file, $filename = null)
	{
		// Return error if the file is not uploaded.
		if (!$file || !file_exists($file) || !is_uploaded_file($file))
		{
			return false;
		}

		// Return error if the file size is zero.
		if (($filesize = filesize($file)) == 0)
		{
			return false;
		}

		// Get the extension.
		$ext = $filename ? strtolower(substr(strrchr($filename, '.'), 1)) : '';
		$mimetype = self::_getMimetype($file);

		$fp = fopen($file, 'rb');
		$first4kb = fread($fp, 4096);

		// Only the original filename describes the media type. PHP assigns the temporary path.
		if($mimetype)
		{
			if(in_array($ext, array('jpg', 'jpeg', 'png', 'gif')) && strpos($mimetype, 'image/') !== 0)
			{
				fclose($fp);
				return false;
			}
			if(preg_match('/^(wm[va]|mpe?g|avi|flv|mp[1-4]|as[fx]|wav|midi?|moo?v|qt|r[am]{1,2}|m4v)$/D', $ext)
				&& !self::_isMedia($mimetype, $ext, $first4kb, $filesize))
			{
				fclose($fp);
				return false;
			}
		}

		// Check the first 4KB of the file for possible XML content.
		$is_xml = preg_match('/<(?:\?xml|svg)\b/i', $first4kb);

		// Check SVG files.
		if (($ext === 'svg' || $is_xml) && !self::_checkSVG($fp, 0, $filesize))
		{
			fclose($fp);
			return false;
		}

		// Check XML files.
		if (($ext === 'xml' || $is_xml) && !self::_checkXML($fp, 0, $filesize))
		{
			fclose($fp);
			return false;
		}

		// Check HTML files.
		if (($ext === 'html' || $ext === 'shtml' || $ext === 'xhtml' || $ext === 'phtml') && !$is_xml && !self::_checkHTML($fp, 0, $filesize))
		{
			fclose($fp);
			return false;
		}

		// Return true if everything is OK.
		fclose($fp);
		return true;
	}

	/**
	 * Keep media exceptions specific to the format. Some versions of
	 * fileinfo report newer MP4 brands and clipped MP3s as binary data.
	 */
	protected static function _isMedia($mimetype, $ext, $head, $filesize)
	{
		if(preg_match('@^(?:audio|video)/@', $mimetype)) return true;

		if($ext === 'rm' && $mimetype === 'application/vnd.rn-realmedia')
		{
			return substr($head, 0, 4) === '.RMF';
		}
		if($ext === 'ram' && $mimetype === 'text/plain' && strlen($head) === $filesize)
		{
			// RAM is a list of stream URLs. XML-based ASX is a separate format.
			$lines = preg_split('/[\r\n]+/', trim($head));
			foreach($lines as $line)
			{
				if(!preg_match('@^(?:rtsp|pnm|https?)://[^\s<>]+$@iD', $line)) return false;
			}
			return true;
		}

		if(preg_match('/^(?:\xEF\xBB\xBF)?\s*</', $head)) return false;
		if($ext === 'mp3' && ($mimetype === 'application/octet-stream' || $mimetype === 'application/x-font-gdos'))
		{
			return self::_hasMp3Frames($head);
		}
		if($ext === 'mp4' && $mimetype === 'application/octet-stream' && substr($head, 4, 4) === 'ftyp')
		{
			$box = unpack('Nsize', substr($head, 0, 4));
			return $box['size'] >= 16 && $box['size'] <= strlen($head) && $box['size'] % 4 === 0
				&& in_array(substr($head, 8, 4), array('iso5', 'iso6', 'XAVC'), true);
		}
		return false;
	}

	// A clipped MP3 can start between frames. Some fileinfo builds also
	// identify silent MP3s as fonts. Require three aligned Layer III headers.
	protected static function _hasMp3Frames($head)
	{
		$rates = array(44100, 48000, 32000);
		$mpeg1 = array(0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0);
		$mpeg2 = array(0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0);
		$length = strlen($head);
		$offset = 0;
		while(($pos = strpos($head, "\xFF", $offset)) !== false && $pos + 4 <= $length)
		{
			$offset = $pos + 1;
			$header = ord($head[$pos + 1]) & 0xFE;
			if($header !== 0xFA && $header !== 0xF2 && $header !== 0xE2) continue;
			$index = (ord($head[$pos + 2]) >> 2) & 3;
			if($index === 3) continue;
			$rate = $rates[$index];
			if($header === 0xF2) $rate /= 2;
			if($header === 0xE2) $rate /= 4;
			for($frame = 0; $frame < 3 && $pos + 4 <= $length; $frame++)
			{
				if($head[$pos] !== "\xFF" || (ord($head[$pos + 1]) & 0xFE) !== $header) break;
				$flags = ord($head[$pos + 2]);
				if((($flags >> 2) & 3) !== $index) break;
				$kbps = $header === 0xFA ? $mpeg1[$flags >> 4] : $mpeg2[$flags >> 4];
				if(!$kbps) break;
				if($frame === 2) return true;
				$pos += (int)(($header === 0xFA ? 144000 : 72000) * $kbps / $rate) + (($flags >> 1) & 1);
			}
		}
		return false;
	}

	/**
	 * Check SVG file for XSS or SSRF vulnerabilities (#1088, #1089)
	 *
	 * @param resource $fp
	 * @param int $from
	 * @param int $to
	 * @return bool
	 */
	protected static function _checkSVG($fp, $from, $to)
	{
		if (self::_matchStream('/<script|<handler\b|xlink:href\s*=\s*"(?!data:)/i', $fp, $from, $to))
		{
			return false;
		}
		if (self::_matchStream('/\b(?:ev:(?:event|listener|observer)|on[a-z]+)\s*=/i', $fp, $from, $to))
		{
			return false;
		}

		return true;
	}

	/**
	 * Check XML file for external entity inclusion.
	 *
	 * @param resource $fp
	 * @param int $from
	 * @param int $to
	 * @return bool
	 */
	protected static function _checkXML($fp, $from, $to)
	{
		if (self::_matchStream('/<!ENTITY/i', $fp, $from, $to))
		{
			return false;
		}

		return true;
	}

	/**
	 * Check HTML file for PHP code, server-side includes, and other nastiness.
	 *
	 * @param resource $fp
	 * @param int $from
	 * @param int $to
	 * @return bool
	 */
	protected static function _checkHTML($fp, $from, $to)
	{
		if (self::_matchStream('/<\?(?!xml\b)|<!--#(?:include|exec|echo|config|fsize|flastmod|printenv)\b/i', $fp, $from, $to))
		{
			return false;
		}

		return true;
	}

	/**
	 * Match a stream against a regular expression.
	 *
	 * This method is useful when dealing with large files,
	 * because we don't need to load the entire file into memory.
	 * We allow a generous overlap in case the matching string
	 * occurs across a block boundary.
	 *
	 * @param string $regexp
	 * @param resource $fp
	 * @param int $from
	 * @param int $to
	 * @param int $block_size (optional)
	 * @param int $overlap_size (optional)
	 * @return bool
	 */
	protected static function _matchStream($regexp, $fp, $from, $to, $block_size = 16384, $overlap_size = 1024)
	{
		fseek($fp, $position = $from);
		while (strlen($content = fread($fp, $block_size + $overlap_size)) > 0)
		{
			if (preg_match($regexp, $content))
			{
				return true;
			}
			fseek($fp, min($to, $position += $block_size));
		}
		return false;
	}

	protected static function _getMimetype($file, $trim_subtype = false)
	{
		if(!extension_loaded('fileinfo'))
		{
			return false;
		}

		$finfo = finfo_open(FILEINFO_MIME_TYPE);
		$mime_type = finfo_file($finfo, $file);
		finfo_close($finfo);

		if($trim_subtype)
		{
			$mime_type = strstr($mime_type, '/', true);
		}

		return $mime_type;
	}
}
/* End of file : UploadFileFilter.class.php */
/* Location: ./classes/security/UploadFileFilter.class.php */
