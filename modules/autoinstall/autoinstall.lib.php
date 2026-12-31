<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

require_once(_XE_PATH_ . 'libs/ftp.class.php');

/**
 * Module installer
 * @author XEHub (developers@xpressengine.com)
 */
class ModuleInstaller
{

	/**
	 * Package information
	 * @var object
	 */
	var $package = NULL;

	/**
	 * Server's base url
	 * @var string
	 */
	var $base_url;

	/**
	 * Temporary directory
	 * @var string
	 */
	var $temp_dir = './files/cache/autoinstall/';

	/**
	 * Install path
	 * @var string
	 */
	var $target_path;

	/**
	 * Downloaded file path
	 * @var string
	 */
	var $download_file;

	/**
	 * ???
	 * @var string
	 */
	var $url;

	/**
	 * Download path
	 * @var string
	 */
	var $download_path;

	/**
	 * FTP password
	 * @var string
	 */
	var $ftp_password;

	/**
	 * Set server's base url
	 *
	 * @param string $url The url to set
	 * @return void
	 */
	function setServerUrl($url)
	{
		$this->base_url = $url;
	}

	/**
	 * Uninstall
	 *
	 * @return BaseObject
	 */
	function uninstall()
	{
		$oModel = getModel('autoinstall');
		$type = $oModel->getTypeFromPath($this->package->path);
		if($type == "module")
		{
			$output = $this->uninstallModule();
			if(!$output->toBool())
			{
				return $output;
			}
		}

		$output = $this->_connect();
		if(!$output->toBool())
		{
			return $output;
		}

		$output = $this->_removeDir($this->package->path);
		$this->_close();
		return $output;
	}

	/**
	 * Set a FTP password
	 *
	 * @param string $ftp_password The password to set.
	 * @return void
	 */
	function setPassword($ftp_password)
	{
		$this->ftp_password = $ftp_password;
	}

	/**
	 * Download file from server
	 *
	 * @return bool
	 */
	function _download()
	{
		if($this->package->path == ".")
		{
			$this->download_file = $this->temp_dir . "xe.tar";
			$this->target_path = "";
			$this->download_path = $this->temp_dir;
		}
		else
		{
			$subpath = trim(substr($this->package->path, 2), '/');
			$this->download_file = $this->temp_dir . $subpath . ".tar";
			$subpatharr = explode("/", $subpath);
			array_pop($subpatharr);
			$this->download_path = $this->temp_dir . implode("/", $subpatharr);
			$this->target_path = implode("/", $subpatharr);
		}

		$postdata = array();
		$postdata["path"] = $this->package->path;
		$postdata["module"] = "resourceapi";
		$postdata["act"] = "procResourceapiDownload";
		$buff = FileHandler::getRemoteResource($this->base_url, NULL, 3, "POST", "application/x-www-form-urlencoded", array(), array(), $postdata);
		if(!is_string($buff) || strlen($buff) < 3)
		{
			return false;
		}
		return $this->_stageFile($this->download_file, $buff);
	}

	/**
	 * Preserve a legacy subdirectory only under the registered extension root.
	 * Ordinary names and core installations keep their existing directory handling.
	 *
	 * @param string $name Member name in the TAR
	 * @return bool
	 */
	protected function _preserveDirectory($name)
	{
		$dir = dirname($name);
		if(!preg_match('~[^a-zA-Z0-9_./-]~', $dir) || ini_get('safe_mode'))
		{
			return false;
		}

		$path = $this->package->path;
		$root = basename($path) . '/';
		return preg_match('~^\./(?:[a-zA-Z0-9_][a-zA-Z0-9_.-]*/)+[a-zA-Z0-9_][a-zA-Z0-9_.()+-]*$~D', $path)
			&& strpos($name, $root) === 0
			&& preg_match('~^(?:[a-zA-Z0-9_\x80-\xff][a-zA-Z0-9_ .()+\[\]\x80-\xff-]*/)+$~D', $dir . '/');
	}

	/**
	 * Check temporary writes before copying any files to the installation.
	 *
	 * @param string $path Temporary file path
	 * @param string $data File contents
	 * @return bool
	 */
	function _stageFile($path, $data)
	{
		$prefix = $this->download_path . '/';
		if(strpos($path, $prefix) === 0 && $this->_preserveDirectory(substr($path, strlen($prefix))))
		{
			$path = FileHandler::getRealPath($path);
			$dir = dirname($path);
			return (is_dir($dir) || @mkdir($dir, 0755, true))
				&& @file_put_contents($path, $data, LOCK_EX) === strlen($data);
		}

		$path = FileHandler::getRealPath($path);
		FileHandler::writeFile($path, $data);
		return is_file($path) && filesize($path) === strlen($data);
	}

	/**
	 * Uninstall module.
	 *
	 * Call module's moduleUninstall() and drop all tables related module
	 *
	 * @return BaseObject
	 */
	function uninstallModule()
	{
		$path_array = explode("/", $this->package->path);
		$target_name = array_pop($path_array);
		$oModule = getModule($target_name, "class");
		if(!$oModule)
		{
			return new BaseObject(-1, 'msg_invalid_request');
		}
		if(!method_exists($oModule, "moduleUninstall"))
		{
			return new BaseObject(-1, 'msg_invalid_request');
		}

		$output = $oModule->moduleUninstall();
		if($output instanceof BaseObject && !$output->toBool())
		{
			return $output;
		}

		$schema_dir = sprintf('%s/schemas/', $this->package->path);
		$schema_files = FileHandler::readDir($schema_dir);
		$oDB = DB::getInstance();
		if(is_array($schema_files))
		{
			foreach($schema_files as $file)
			{
				$filename_arr = explode(".", $file);
				$filename = array_shift($filename_arr);
				$oDB->dropTable($filename);
			}
		}
		return new BaseObject();
	}

	/**
	 * Install module
	 *
	 * Call module's moduleInstall(), moduleUpdate() and create tables.
	 *
	 * @return void
	 */
	function installModule()
	{
		$path = $this->package->path;
		if($path != ".")
		{
			$path_array = explode("/", $path);
			$target_name = array_pop($path_array);
			$type = substr(array_pop($path_array), 0, -1);
		}

		if($type == "module")
		{
			$oModuleModel = getModel('module');
			$oInstallController = getController('install');
			$module_path = ModuleHandler::getModulePath($target_name);
			if($oModuleModel->checkNeedInstall($target_name))
			{
				$oInstallController->installModule($target_name, $module_path);
			}
			if($oModuleModel->checkNeedUpdate($target_name))
			{
				$oModule = getModule($target_name, 'class');
				if(method_exists($oModule, 'moduleUpdate'))
				{
					$oModule->moduleUpdate();
				}
			}
		}
	}

	/**
	 * Install module.
	 *
	 * Download file and install module
	 *
	 * @return BaseObject
	 */
	function install()
	{
		// Concurrent attempts must not reuse or remove each other's staged files.
		$base_dir = $this->temp_dir;
		$this->temp_dir .= uniqid('install-', true) . '/';
		$file_list = $this->_download() === false ? false : $this->_unPack();
		if(!$file_list)
		{
			$output = new BaseObject(-1, $file_list === false ? 'msg_incomplete_package' : 'msg_package_files_missing');
		}
		else
		{
			$output = $this->_copyDir($file_list);
			if($output->toBool())
			{
				$this->installModule();
			}
		}

		FileHandler::removeDir($this->temp_dir);
		$this->temp_dir = $base_dir;
		return $output;
	}

	/**
	 * Untar a downloaded tar ball
	 *
	 * @return array|false File list, or false on incomplete input or a failed temporary write.
	 */
	function _unPack()
	{
		require_once(_XE_PATH_ . 'libs/tar.class.php');

		$oTar = new tar();
		if(!$oTar->openTAR($this->download_file) || !$oTar->hasEndMarker)
		{
			return false;
		}

		$_files = $oTar->files;
		$file_list = array();
		if(is_array($_files))
		{
			foreach($_files as $key => $info)
			{
				// All transport adapters strip the same three-byte core prefix.
				$name = $info['name'];
				if(($this->package->path === '.' && (strncmp($name, 'xe/', 3) !== 0 || strlen($name) === 3))
					|| $name === '' || preg_match('~^/|(?:^|/)\.\.(?:/|$)|[\x00-\x1f\x7f:]~', str_replace('\\', '/', $name))
					|| !$this->_stageFile($this->download_path . "/" . $name, $info['file']))
				{
					return false;
				}
				$file_list[] = $name;
			}
		}
		return $file_list;
	}

	/**
	 * Remove directory
	 *
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeDir($path)
	{
		$real_path = FileHandler::getRealPath($path);
		$oDir = dir($path);
		$files = array();
		while($file = $oDir->read())
		{
			if($file == "." || $file == "..")
			{
				continue;
			}
			$files[] = $file;
		}

		foreach($files as $file)
		{
			$file_path = $path . "/" . $file;
			if(is_dir(FileHandler::getRealPath($file_path)))
			{
				$output = $this->_removeDir($file_path);
				if(!$output->toBool())
				{
					return $output;
				}
			}
			else
			{
				$output = $this->_removeFile($file_path);
				if(!$output->toBool())
				{
					return $output;
				}
			}
		}
		$output = $this->_removeDir_real($path);
		return $output;
	}

	/**
	 * Write the version indicator only after the other files have succeeded.
	 *
	 * @param array $file_list Staged file names
	 * @return void
	 */
	protected function _moveVersionLast(&$file_list)
	{
		$version_file = 'xe/config/config.inc.php';
		if($this->package->path !== '.')
		{
			$model = getModel('autoinstall');
			$type = $model->getTypeFromPath($this->package->path);
			$version_file = basename($this->package->path) . $model->getConfigFilePath($type);
		}

		foreach($file_list as $key => $name)
		{
			// Some old archives include a current-directory segment in the name.
			if(preg_replace('~(^|/)(?:\./)+~', '$1', $name) === $version_file)
			{
				unset($file_list[$key]);
				$file_list[] = $name;
				break;
			}
		}
	}
}

/**
 * FTP and SFTP write into the same installation tree visible to PHP.
 */
abstract class RemoteModuleInstaller extends ModuleInstaller
{
	abstract protected function _makeRemoteDirectory($path, $local);
	abstract protected function _uploadFile($source, $target);

	/**
	 * @param string $path Local file name
	 * @param string $remote Remote file name
	 * @param int $size Staged byte count
	 * @param string $source Staged file name
	 * @return bool
	 */
	protected function _uploadComplete($path, $remote, $size, $source)
	{
		clearstatcache(true, $path);
		if(@filesize($path) !== $size)
		{
			return false;
		}

		// The previous version can have the same size as the new file.
		$digest = @hash_file('sha256', $source);
		return $digest !== false && @hash_file('sha256', $path) === $digest;
	}

	/**
	 * @param array $file_list Staged file names
	 * @return BaseObject
	 */
	function _copyDir(&$file_list)
	{
		if(!$this->ftp_password)
		{
			return new BaseObject(-1, 'msg_ftp_password_input');
		}

		// A remote server may transcode a name before PHP can verify the target.
		foreach($file_list as $name)
		{
			if(!preg_match('//u', $name))
			{
				return new BaseObject(-1, 'msg_remote_filename_encoding');
			}
		}

		$this->_moveVersionLast($file_list);
		$output = $this->_connect();
		if(!$output->toBool())
		{
			return $output;
		}

		$root = (string)$this->ftp_info->ftp_root_path;
		if($root !== '' && substr($root, -1) !== '/')
		{
			$root .= '/';
		}
		$attempted = array();
		foreach($file_list as $name)
		{
			$file = $this->package->path === '.' ? substr($name, 3) : $this->target_path . '/' . $name;
			$dir = '';
			foreach(explode('/', dirname($file)) as $part)
			{
				if($part === '' || $part === '.')
				{
					continue;
				}
				$dir .= $part;
				$local = FileHandler::getRealPath('./' . $dir);
				if(!is_dir($local) && !$this->_makeRemoteDirectory($root . $dir, $local))
				{
					$output = new BaseObject(-1, 'msg_install_copy_failed');
					break 2;
				}
				$dir .= '/';
			}

			$source = FileHandler::getRealPath($this->download_path . '/' . $name);
			$path = FileHandler::getRealPath('./' . $file);
			// Even a failed upload may have changed part of the destination.
			$attempted[] = $path;
			$size = @filesize($source);
			if($size === false || !$this->_uploadFile($source, $root . $file))
			{
				$output = new BaseObject(-1, 'msg_install_copy_failed');
				break;
			}
			if(!$this->_uploadComplete($path, $root . $file, $size, $source))
			{
				$output = new BaseObject(-1, 'msg_install_copy_failed');
				break;
			}
		}

		FileHandler::clearStatCache($attempted, true);
		FileHandler::invalidateOpcache($attempted);
		$this->_close();
		return $output;
	}

}

/**
 * Module installer for SFTP
 * @author XEHub (developers@xpressengine.com)
 */
class SFTPModuleInstaller extends RemoteModuleInstaller
{

	/**
	 * FTP information
	 * @var object
	 */
	var $ftp_info = NULL;

	/**
	 * SFTP connection
	 * @var resource
	 */
	var $connection = NULL;

	/**
	 * SFTP resource
	 * @var resource
	 */
	var $sftp = NULL;

	/**
	 * Constructor
	 *
	 * @param object $package Package information
	 * @return void
	 */
	function __construct(&$package)
	{
		$this->package = &$package;
		$this->ftp_info = Context::getFTPInfo();
	}

	/**
	 * Connect to SFTP
	 *
	 * @return BaseObject
	 */
	function _connect()
	{
		if(!function_exists('ssh2_connect'))
		{
			return new BaseObject(-1, 'msg_sftp_not_supported');
		}

		if(!$this->ftp_info->ftp_user || !$this->ftp_info->sftp || $this->ftp_info->sftp != 'Y')
		{
			return new BaseObject(-1, 'msg_ftp_invalid_auth_info');
		}

		if($this->ftp_info->ftp_host)
		{
			$ftp_host = $this->ftp_info->ftp_host;
		}
		else
		{
			$ftp_host = "127.0.0.1";
		}
		$this->connection = @ssh2_connect($ftp_host, $this->ftp_info->ftp_port);
		if(!$this->connection)
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_ftp_not_connected'), 'host'));
		}
		if(!@ssh2_auth_password($this->connection, $this->ftp_info->ftp_user, $this->ftp_password))
		{
			$this->_close();
			return new BaseObject(-1, 'msg_ftp_invalid_auth_info');
		}
		$this->sftp = @ssh2_sftp($this->connection);
		if(!$this->sftp)
		{
			$this->_close();
			return new BaseObject(-1, 'msg_sftp_not_supported');
		}
		$_SESSION['ftp_password'] = $this->ftp_password;
		return new BaseObject();
	}

	/**
	 * Close
	 *
	 * @return void
	 */
	function _close()
	{
		$this->sftp = NULL;
		$this->connection = NULL;
	}

	/**
	 * Remove file
	 *
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeFile($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = $this->ftp_info->ftp_root_path . $path;

		if(!@ssh2_sftp_unlink($this->sftp, $target_path))
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_delete_file_failed'), $path));
		}
		return new BaseObject();
	}

	/**
	 * Remove Directory
	 *
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeDir_real($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = $this->ftp_info->ftp_root_path . $path;

		if(!@ssh2_sftp_rmdir($this->sftp, $target_path))
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_delete_dir_failed'), $path));
		}
		return new BaseObject();
	}

	protected function _makeRemoteDirectory($path, $local)
	{
		return @ssh2_sftp_mkdir($this->sftp, $path, 0755);
	}

	protected function _uploadFile($source, $target)
	{
		return @ssh2_scp_send($this->connection, $source, $target);
	}

	/**
	 * Check the server after an early local read, then confirm the installed file.
	 *
	 * @param string $path Local file name
	 * @param string $remote Remote file name
	 * @param int $size Staged byte count
	 * @param string $source Staged file name
	 * @return bool
	 */
	protected function _uploadComplete($path, $remote, $size, $source)
	{
		if(parent::_uploadComplete($path, $remote, $size, $source))
		{
			return true;
		}

		$stat = @ssh2_sftp_stat($this->sftp, $remote);
		return isset($stat['size']) && $stat['size'] == $size && parent::_uploadComplete($path, $remote, $size, $source);
	}
}

/**
 * Module installer for PHP FTP
 * @author XEHub (developers@xpressengine.com)
 */
class PHPFTPModuleInstaller extends RemoteModuleInstaller
{

	/**
	 * FTP information
	 * @var object
	 */
	var $ftp_info = NULL;

	/**
	 * FTP connection
	 * @var resource
	 */
	var $connection = NULL;

	/**
	 * Constructor
	 *
	 * @param object $package Package information
	 * @var void
	 */
	function __construct(&$package)
	{
		$this->package = &$package;
		$this->ftp_info = Context::getFTPInfo();
	}

	/**
	 * Connect to FTP
	 *
	 * @return BaseObject
	 */
	function _connect()
	{
		if($this->ftp_info->ftp_host)
		{
			$ftp_host = $this->ftp_info->ftp_host;
		}
		else
		{
			$ftp_host = "127.0.0.1";
		}

		$this->connection = ftp_connect($ftp_host, $this->ftp_info->ftp_port);
		if(!$this->connection)
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_ftp_not_connected'), 'host'));
		}

		$login_result = @ftp_login($this->connection, $this->ftp_info->ftp_user, $this->ftp_password);
		if(!$login_result)
		{
			$this->_close();
			return new BaseObject(-1, 'msg_ftp_invalid_auth_info');
		}

		$_SESSION['ftp_password'] = $this->ftp_password;
		if($this->ftp_info->ftp_pasv != "N")
		{
			ftp_pasv($this->connection, TRUE);
		}
		return new BaseObject();
	}

	/**
	 * Remove file
	 *
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeFile($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = $this->ftp_info->ftp_root_path . $path;

		if(!@ftp_delete($this->connection, $target_path))
		{
			return new BaseObject(-1, "failed to delete file " . $path);
		}
		return new BaseObject();
	}

	/**
	 * Remove directory
	 *
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeDir_real($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = $this->ftp_info->ftp_root_path . $path;

		if(!@ftp_rmdir($this->connection, $target_path))
		{
			return new BaseObject(-1, "failed to delete directory " . $path);
		}
		return new BaseObject();
	}

	/**
	 * Close
	 *
	 * @return void
	 */
	function _close()
	{
		ftp_close($this->connection);
	}

	protected function _makeRemoteDirectory($path, $local)
	{
		if(!@ftp_mkdir($this->connection, $path))
		{
			return false;
		}
		// Some FTP servers create the requested mode but do not support SITE CHMOD.
		if(strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' || (@fileperms($local) & 0777) === 0755)
		{
			return true;
		}
		if(function_exists('ftp_chmod'))
		{
			return @ftp_chmod($this->connection, 0755, $path);
		}
		return @ftp_site($this->connection, 'CHMOD 755 ' . $path);
	}

	protected function _uploadFile($source, $target)
	{
		return @ftp_put($this->connection, $target, $source, FTP_BINARY);
	}
}

/**
 * Module installer for FTP
 * @author XEHub (developers@xpressengine.com)
 */
class FTPModuleInstaller extends RemoteModuleInstaller
{

	/**
	 * FTP instance
	 * @var FTP
	 */
	var $oFtp = NULL;

	/**
	 * FTP information
	 * @var object
	 */
	var $ftp_info = NULL;

	/**
	 * Constructor
	 *
	 * @param object $package Package information
	 */
	function __construct(&$package)
	{
		$this->package = &$package;
		$this->ftp_info = Context::getFTPInfo();
	}

	/**
	 * Connect to FTP
	 *
	 * @return BaseObject
	 */
	function _connect()
	{
		if($this->ftp_info->ftp_host)
		{
			$ftp_host = $this->ftp_info->ftp_host;
		}
		else
		{
			$ftp_host = "127.0.0.1";
		}

		$this->oFtp = new ftp();
		if(!$this->oFtp->ftp_connect($ftp_host, $this->ftp_info->ftp_port))
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_ftp_not_connected'), 'host'));
		}
		if(!$this->oFtp->ftp_login($this->ftp_info->ftp_user, $this->ftp_password))
		{
			$this->_close();
			return new BaseObject(-1, 'msg_ftp_invalid_auth_info');
		}
		$_SESSION['ftp_password'] = $this->ftp_password;
		return new BaseObject();
	}

	/**
	 * Remove file
	 *
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeFile($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = $this->ftp_info->ftp_root_path . $path;

		if(!$this->oFtp->ftp_delete($target_path))
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_delete_file_failed'), $path));
		}
		return new BaseObject();
	}

	/**
	 * Remove directory
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeDir_real($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = $this->ftp_info->ftp_root_path . $path;

		if(!$this->oFtp->ftp_rmdir($target_path))
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_delete_dir_failed'), $path));
		}
		return new BaseObject();
	}

	/**
	 * Close
	 *
	 * @return void
	 */
	function _close()
	{
		$this->oFtp->ftp_quit();
	}

	protected function _makeRemoteDirectory($path, $local)
	{
		if(!$this->oFtp->ftp_mkdir($path))
		{
			return false;
		}
		return (@fileperms($local) & 0777) === 0755 || $this->oFtp->ftp_site('CHMOD 755 ' . $path);
	}

	protected function _uploadFile($source, $target)
	{
		return $this->oFtp->ftp_put($target, $source);
	}
}

/**
 * Module installer for Direct. Not use FTP
 * @author XEHub (developers@xpressengine.com)
 */
class DirectModuleInstaller extends ModuleInstaller
{
	/**
	 * Constructor
	 *
	 * @param object $package Package information
	 */
	function __construct(&$package)
	{
		$this->package = &$package;
	}

	/**
	 * empty
	 *
	 * @return BaseObject
	 */
	function _connect()
	{
		return new BaseObject();
	}

	/**
	 * Remove file
	 *
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeFile($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = FileHandler::getRealPath($path);

		if(!FileHandler::removeFile($target_path))
		{
			return new BaseObject(-1, sprintf(Context::getLang('msg_delete_file_failed'), $path));
		}
		return new BaseObject();
	}

	/**
	 * Remove directory
	 * @param string $path Path to remove
	 * @return BaseObject
	 */
	function _removeDir_real($path)
	{
		if(substr($path, 0, 2) == "./")
		{
			$path = substr($path, 2);
		}
		$target_path = FileHandler::getRealPath($path);

		FileHandler::removeDir($target_path);

		return new BaseObject();
	}

	/**
	 * Close
	 *
	 * @return void
	 */
	function _close()
	{
	}

	/**
	 * Copy directory
	 *
	 * @param array $file_list File list to copy
	 * @return BaseObject
	 */
	function _copyDir(&$file_list)
	{
		$output = $this->_connect();
		if(!$output->toBool())
		{
			return $output;
		}
		$copied = array();
		$files = array();
		$this->_moveVersionLast($file_list);

		// Check every destination before creating any directories.
		foreach($file_list as $name)
		{
			$file = $this->package->path === '.' ? substr($name, 3) : $name;
			$path = FileHandler::getRealPath('./' . $this->target_path . '/' . $file);
			$dir = dirname($path);
			while(!file_exists($dir) && !is_link($dir) && dirname($dir) !== $dir)
			{
				$dir = dirname($dir);
			}
			if(!is_dir($dir) || !is_writable($dir) || is_dir($path))
			{
				$this->_close();
				return new BaseObject(-1, 'msg_install_copy_failed');
			}
			$files[$name] = $path;
		}

		foreach($files as $name => $path)
		{
			$dir = dirname($path);
			if(!is_dir($dir))
			{
				if($this->_preserveDirectory($name))
				{
					@mkdir($dir, 0755, true);
				}
				else
				{
					FileHandler::makeDir($dir);
				}
			}
			$source = FileHandler::getRealPath($this->download_path . '/' . $name);
			if(!$this->_replaceFile($source, $path))
			{
				$output = new BaseObject(-1, 'msg_install_copy_failed');
				break;
			}
			$copied[] = $path;
		}

		FileHandler::clearStatCache($copied, true);
		FileHandler::invalidateOpcache($copied);
		$this->_close();
		return $output;
	}

	/**
	 * Publish only a complete file on the destination filesystem.
	 *
	 * @param string $source Staged file
	 * @param string $target Installation path
	 * @return bool
	 */
	protected function _replaceFile($source, $target)
	{
		$dir = realpath(dirname($target));
		$size = @filesize($source);
		if($dir === false || $size === false)
		{
			return false;
		}
		// Keep an existing file's access bits. New files follow the site's umask.
		$mode = 0666 & ~umask();
		if(!is_link($target) && is_file($target))
		{
			$existing = @fileperms($target);
			if($existing === false)
			{
				return false;
			}
			$mode = $existing & 0777;
		}
		$temp = @tempnam($dir, '.xe-');
		if($temp === false)
		{
			return false;
		}
		$ok = realpath(dirname($temp)) === $dir && @copy($source, $temp);
		FileHandler::clearStatCache($temp);
		if($ok && @filesize($temp) === $size && @chmod($temp, $mode) && @rename($temp, $target))
		{
			return true;
		}
		@unlink($temp);
		return false;
	}

}
/* End of file autoinstall.lib.php */
/* Location: ./modules/autoinstall/autoinstall.lib.php */
