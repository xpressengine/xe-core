<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * The admin controller class of the rss module
 *
 * @author XEHub (developers@xpressengine.com)
 */
class rssAdminController extends rss
{
	/** @var array|null Form settings and writer snapshot for the duration of setFeedConfig(). */
	private $pendingFeed;

	/**
	 * Initialization
	 *
	 * @return void
	 */
	function init()
	{
	}

	/**
	 * All RSS feeds configurations
	 *
	 * @return void|BaseObject
	 */
	function procRssAdminInsertConfig()
	{
		$config = Context::getRequestVars();
		$config->feed_document_count = (int)$config->feed_document_count;
		if(empty($config->use_total_feed) || !in_array($config->use_total_feed, array('Y', 'N')))
		{
			return new BaseObject(-1, 'msg_invalid_request');
		}

		if(Context::getInstance()->isUploadRejected('image'))
		{
			Context::loadLang(_XE_PATH_ . 'modules/file/lang');
			return new BaseObject(-1, 'msg_file_upload_error');
		}

		$output = $this->saveFeedForm($config);
		if(!$output->toBool()) return $output;

		$this->setMessage('success_updated', 'info');
		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispRssAdminIndex');
		$this->setRedirectUrl($returnUrl);
	}

	public function procRssAdminDeleteFeedImage()
	{
		if(Context::get('del_image') != 'Y') return new BaseObject(-1, 'fail_to_delete');

		$output = $this->saveFeedForm(null);
		if(!$output->toBool()) return $output;
		return new BaseObject(0, 'success_updated');
	}

	/**
	 * RSS Module configurations
	 *
	 * @return void
	 */
	function procRssAdminInsertModuleConfig()
	{
		$config_vars = Context::getRequestVars();

		$openRssList = $config_vars->open_rss;
		$openTotalFeedList = $config_vars->open_total_feed;
		$feedDescriptionList = $config_vars->feed_description;
		$feedCopyrightList = $config_vars->feed_copyright;
		$targetModuleSrl = $config_vars->target_module_srl;

		if($targetModuleSrl && !is_array($openRssList))
		{
			$openRssList = array($targetModuleSrl => $openRssList);
			$openTotalFeedList = array($targetModuleSrl => $openTotalFeedList);
			$feedDescriptionList = array($targetModuleSrl => $feedDescriptionList);
			$feedCopyrightList = array($targetModuleSrl => $feedCopyrightList);
		}

		if(is_array($openRssList))
		{
			if(!getModel('module')->isModuleManager(array_keys($openRssList))) return new BaseObject(-1, 'msg_not_permitted');

			foreach($openRssList AS $module_srl=>$open_rss)
			{
				if(!$module_srl || !$open_rss)
				{
					return new BaseObject(-1, 'msg_invalid_request');
				}

				if(!in_array($open_rss, array('Y','H','N'))) $open_rss = 'N';

				$this->setRssModuleConfig($module_srl, $open_rss, $openTotalFeedList[$module_srl], $feedDescriptionList[$module_srl], $feedCopyrightList[$module_srl]);
			}
		}

		//$this->setError(0);
		$this->setMessage('success_updated', 'info');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispBoardAdminContent');
		$this->setRedirectUrl($returnUrl);
	}

	/**
	 * @return BaseObject Query result from the primary, bypassing the configuration cache.
	 */
	private function readFeedConfig()
	{
		$db = DB::getInstance();
		$args = new stdClass();
		$args->module = 'rss';
		$args->site_srl = 0;
		return $db->executeQuery('module.getModuleConfig', $args, null, 'master');
	}

	/**
	 * @param object|null $config Submitted settings, or null to remove only the feed image.
	 * @return BaseObject
	 */
	private function saveFeedForm($config)
	{
		$current = $this->readFeedConfig();
		if(!$current->toBool()) return $current;

		$exists = isset($current->data->config);
		$old = $exists ? unserialize($current->data->config) : new stdClass();
		$old_image = isset($old->image) ? $old->image : '';
		$path = './files/attach/images/rss/';
		$staged = '';
		if($config === null)
		{
			if(!$old_image) return new BaseObject();
			$config = $old;
			$config->image = '';
		}
		else
		{
			$file = isset($config->image) ? $config->image : null;
			// Only the dedicated image delete action can clear the reference.
			unset($config->del_image);
			$config->image = $old_image;
			if($file && (!isset($file['error']) || $file['error'] != UPLOAD_ERR_NO_FILE))
			{
				if(empty($file['tmp_name']) || !empty($file['error']) || !is_uploaded_file($file['tmp_name'])
					|| !checkUploadedFile($file['tmp_name'], $file['name']) || !preg_match('/\.(jpg|jpeg|gif|png)$/i', $file['name'], $ext))
				{
					return new BaseObject(-1, 'msg_rss_invalid_image_format');
				}
				$staged = $path . uniqid('feed_', true) . '.' . strtolower($ext[1]);
				$config->image = $staged;
			}
		}

		if($staged)
		{
			if(!FileHandler::makeDir($path)) return new BaseObject(-1, 'msg_error_occured');
			$reservation = @fopen($staged, 'x');
			if(!$reservation) return new BaseObject(-1, 'msg_error_occured');
			fclose($reservation);
			if(!move_uploaded_file($file['tmp_name'], $staged))
			{
				FileHandler::removeFile($staged);
				return new BaseObject(-1, 'msg_error_occured');
			}
		}

		$previous = $this->pendingFeed;
		$this->pendingFeed = array($config, $current);
		try
		{
			$output = $this->setFeedConfig($config);
		}
		catch(Exception $e)
		{
			$this->pendingFeed = $previous;
			throw $e;
		}
		catch(Throwable $e)
		{
			$this->pendingFeed = $previous;
			throw $e;
		}
		$this->pendingFeed = $previous;

		if(!($output instanceof BaseObject)) return new BaseObject(-1, 'msg_error_occured');
		if(!$staged && $old_image === $config->image) return $output;

		// Only remove a file after the writer confirms which image is referenced.
		$saved = $this->readFeedConfig();
		if(!$saved->toBool()) return $saved;
		$db = DB::getInstance();
		$stored = isset($saved->data->config) ? unserialize($saved->data->config) : null;
		if(!$output->toBool())
		{
			if($staged && !$db->transaction_started && (!isset($saved->data->config)
				|| (is_object($stored) && (!isset($stored->image) || $stored->image !== $staged))))
			{
				FileHandler::removeFile($staged);
			}
			return $output;
		}
		if(!isset($stored->image) || $stored->image !== $config->image)
		{
			return new BaseObject(-1, 'msg_error_occured');
		}
		if(!$db->transaction_started && $old_image && $old_image !== $stored->image
			&& dirname($old_image) . '/' === $path)
		{
			FileHandler::removeFile($old_image);
		}
		return $output;
	}

	/**
	 * Save the global feed settings without deleting the previous row first.
	 *
	 * @param object $config Global feed settings.
	 * @return BaseObject An error if the stored settings cannot be verified.
	 */
	function setFeedConfig($config)
	{
		$current = $this->pendingFeed && $this->pendingFeed[0] === $config
			? $this->pendingFeed[1] : $this->readFeedConfig();
		if(!$current->toBool()) return $current;

		$db = DB::getInstance();
		$args = new stdClass();
		$args->module = 'rss';
		$args->site_srl = 0;
		$args->config = serialize($config);
		// Non-strict MySQL can silently truncate a TEXT column.
		if($db instanceof DBMysql && strlen($args->config) > 65535)
		{
			return new BaseObject(-1, 'msg_error_occured');
		}
		$exists = isset($current->data->config);
		if($exists) $args->previous = $current->data->config;
		$output = executeQuery($exists ? 'rss.updateFeedConfig' : 'module.insertModuleConfig', $args);
		if(!$output->toBool()) return $output;

		unset($GLOBALS['__ModuleConfig__'][0]['rss']);
		$cache = CacheHandler::getInstance('object', null, true);
		if($cache->isSupport()) $cache->invalidateGroupKey('site_and_module');

		// The form checks the saved image after the extension returns.
		$saved = $this->readFeedConfig();
		if(!$saved->toBool()) return $saved;
		if(!isset($saved->data->config) || $saved->data->config !== $args->config)
		{
			return new BaseObject(-1, 'msg_error_occured');
		}
		return $output;
	}

	/**
	 * A function t configure the RSS module
	 *
	 * @param integer $module_srl Module_srl
	 * @param string $open_rss Choose open rss type. Y : Open all, H : Open summary, N : Not open
	 * @param string $open_total_feed N : use open total feed, T_N : not use open total feed
	 * @param string $feed_description Default value is 'N'
	 * @param string $feed_copyright Default value is 'N'
	 * @return BaseObject
	 */
	function setRssModuleConfig($module_srl, $open_rss, $open_total_feed = 'N', $feed_description = 'N', $feed_copyright = 'N')
	{
		$oModuleController = getController('module');
		$config = new stdClass;
		$config->open_rss = $open_rss;
		$config->open_total_feed = $open_total_feed;
		if($feed_description != 'N') { $config->feed_description = $feed_description; }
		if($feed_copyright != 'N') { $config->feed_copyright = $feed_copyright; }
		$oModuleController->insertModulePartConfig('rss',$module_srl,$config);
		return new BaseObject();
	}
}
/* End of file rss.admin.controller.php */
/* Location: ./modules/rss/rss.admin.controller.php */
