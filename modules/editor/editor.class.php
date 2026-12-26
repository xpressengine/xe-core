<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * @class  editor
 * @author XEHub (developers@xpressengine.com)
 * @brief high class of the editor odule 
 */
class editor extends ModuleObject
{
	/** Leave omitted choices local to their original module. */
	protected function keepEditorSkins($settings, $previous)
	{
		foreach(array('editor_skin', 'comment_editor_skin') as $field)
		{
			if(!isset($settings->{$field}) && isset($previous->{$field}))
			{
				$settings->{$field} = $previous->{$field};
			}
		}
	}

	/** Validate both choices before starting a multi-module update. */
	protected function hasValidEditorSkins()
	{
		$oModuleModel = getModel('module');
		foreach(array('editor_skin', 'comment_editor_skin') as $field)
		{
			$skin = Context::get($field);
			if($skin !== NULL && $skin !== '' && !$oModuleModel->isInstalledSkin($this->module_path, $skin))
			{
				return false;
			}
		}
		return true;
	}

	/**
	 * @brief Check that the number kept in a draft may be used as an upload target of the current writer
	 * A comment number is never accepted. A number issued to or restored by this session is accepted. Any other number
	 * must have unregistered attachments only, all from the same member or, for a guest, from guests at the same address.
	 */
	protected function isOwnUploadTarget($upload_target_srl)
	{
		if(!$upload_target_srl) return false;

		$oCommentModel = getModel('comment');
		$oComment = $oCommentModel->getComment($upload_target_srl);
		if($oComment->isExists()) return false;
		if(checkUserSequence($upload_target_srl)) return true;

		$oFileModel = getModel('file');
		$file_list = $oFileModel->getFiles($upload_target_srl);
		if(!$file_list) return false;

		$oMemberModel = getModel('member');
		$member_srl = (int)$oMemberModel->getLoggedMemberSrl();
		foreach($file_list as $file_info)
		{
			if($file_info->isvalid == 'Y') return false;
			// A target is issued before its first attachment. An older attachment means the number was only guessed.
			if($file_info->file_srl < $upload_target_srl) return false;
			if((int)$file_info->member_srl !== $member_srl) return false;
			if(!$member_srl && $file_info->ipaddress !== $_SERVER['REMOTE_ADDR']) return false;
		}
		return true;
	}

	/**
	 * @brief Implement if additional tasks are necessary when installing
	 */
	function moduleInstall()
	{
		// Register action forward (to use in administrator mode)
		$oModuleController = getController('module');
		// Add the default editor component
		$oEditorController = getAdminController('editor');
		$oEditorController->insertComponent('colorpicker_text',true);
		$oEditorController->insertComponent('colorpicker_bg',true);
		$oEditorController->insertComponent('emoticon',true);
		$oEditorController->insertComponent('url_link',true);
		$oEditorController->insertComponent('image_link',true);
		$oEditorController->insertComponent('multimedia_link',true);
		$oEditorController->insertComponent('quotation',true);
		$oEditorController->insertComponent('table_maker',true);
		$oEditorController->insertComponent('poll_maker',true);
		$oEditorController->insertComponent('image_gallery',true);
		// Create a directory to use in the editor module
		FileHandler::makeDir('./files/cache/editor');
		// 2007. 10. 17 Add a trigger to delete automatically saved document whenever the document(insert or update) is modified
		$oModuleController->insertTrigger('document.insertDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after');
		$oModuleController->insertTrigger('document.updateDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after');
		// 2007. 10. 23 Add an editor trigger on the module addition setup
		$oModuleController->insertTrigger('module.dispAdditionSetup', 'editor', 'view', 'triggerDispEditorAdditionSetup', 'before');
		// 2009. 04. 14 Add a trigger from compiled codes of the editor component
		$oModuleController->insertTrigger('display', 'editor', 'controller', 'triggerEditorComponentCompile', 'before');

		return new BaseObject();
	}

	/**
	 * @brief a method to check if successfully installed
	 */
	function checkUpdate()
	{
		$oDB = &DB::getInstance();
		$oModuleModel = getModel('module');
		$oModuleController = getController('module');
		$version_update_id = implode('.', array(__CLASS__, __XE_VERSION__, 'updated'));
		if($oModuleModel->needUpdate($version_update_id))
		{
			// 2009. 06. 15 Save module_srl when auto-saving
			if(!$oDB->isColumnExists("editor_autosave","module_srl")) return true;
			if(!$oDB->isIndexExists("editor_autosave","idx_module_srl")) return true;

			// 2007. 10. 17 Add a trigger to delete automatically saved document whenever the document(insert or update) is modified
			if(!$oModuleModel->getTrigger('document.insertDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after')) return true;
			if(!$oModuleModel->getTrigger('document.updateDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after')) return true;
			// 2007. 10. 23 Add an editor trigger on the module addition setup
			if(!$oModuleModel->getTrigger('module.dispAdditionSetup', 'editor', 'view', 'triggerDispEditorAdditionSetup', 'before')) return true;
			// 2009. 04. 14 Add a trigger from compiled codes of the editor component
			if(!$oModuleModel->getTrigger('display', 'editor', 'controller', 'triggerEditorComponentCompile', 'before')) return true;
			// 2009. 06. 19 Remove unused trigger
			if($oModuleModel->getTrigger('file.getIsPermitted', 'editor', 'controller', 'triggerSrlSetting', 'before')) return true;

			// 2012. 08. 29 Add a trigger to copy additional setting when the module is copied 
			if(!$oModuleModel->getTrigger('module.procModuleAdminCopyModule', 'editor', 'controller', 'triggerCopyModule', 'after')) return true;

			if(!$oDB->isColumnExists("editor_autosave", "certify_key")) return true;
			if(!$oDB->isIndexExists('editor_autosave', 'idx_certify_key')) return true;

			$oModuleController->insertUpdatedLog($version_update_id);
		}

		return false;
	}

	/**
	 * @brief Execute update
	 */
	function moduleUpdate()
	{
		$oDB = &DB::getInstance();
		$oModuleModel = getModel('module');
		$oModuleController = getController('module');
		$version_update_id = implode('.', array(__CLASS__, __XE_VERSION__, 'updated'));
		if($oModuleModel->needUpdate($version_update_id))
		{
			// Save module_srl when auto-saving 15/06/2009
			if(!$oDB->isColumnExists("editor_autosave","module_srl")) 
				$oDB->addColumn("editor_autosave","module_srl","number",11);

			// create an index on module_srl
			if(!$oDB->isIndexExists("editor_autosave","idx_module_srl")) $oDB->addIndex("editor_autosave","idx_module_srl", "module_srl");

			// 2007. 10. 17 Add a trigger to delete automatically saved document whenever the document(insert or update) is modified
			if(!$oModuleModel->getTrigger('document.insertDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after')) 
				$oModuleController->insertTrigger('document.insertDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after');
			if(!$oModuleModel->getTrigger('document.updateDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after')) 
				$oModuleController->insertTrigger('document.updateDocument', 'editor', 'controller', 'triggerDeleteSavedDoc', 'after');
			// 2007. 10. Add an editor trigger on the module addition setup
			if(!$oModuleModel->getTrigger('module.dispAdditionSetup', 'editor', 'view', 'triggerDispEditorAdditionSetup', 'before')) 
				$oModuleController->insertTrigger('module.dispAdditionSetup', 'editor', 'view', 'triggerDispEditorAdditionSetup', 'before');
			// 2009. 04. 14 Add a trigger from compiled codes of the editor component
			if(!$oModuleModel->getTrigger('display', 'editor', 'controller', 'triggerEditorComponentCompile', 'before')) 
				$oModuleController->insertTrigger('display', 'editor', 'controller', 'triggerEditorComponentCompile', 'before');
			// 2009. 06. 19 Remove unused trigger
			if($oModuleModel->getTrigger('file.getIsPermitted', 'editor', 'controller', 'triggerSrlSetting', 'before')) 
				$oModuleController->deleteTrigger('file.getIsPermitted', 'editor', 'controller', 'triggerSrlSetting', 'before');

			// 2012. 08. 29 Add a trigger to copy additional setting when the module is copied 
			if(!$oModuleModel->getTrigger('module.procModuleAdminCopyModule', 'editor', 'controller', 'triggerCopyModule', 'after'))
			{
				$oModuleController->insertTrigger('module.procModuleAdminCopyModule', 'editor', 'controller', 'triggerCopyModule', 'after');
			}

			// @see https://github.com/xpressengine/xe-core/issues/2229
			if(!$oDB->isColumnExists('editor_autosave','certify_key'))
			{
				$oDB->addColumn('editor_autosave', 'certify_key', 'varchar', 100);
			}
			if(!$oDB->isIndexExists("editor_autosave","idx_certify_key"))
			{
				$oDB->addIndex("editor_autosave","idx_certify_key", "certify_key");
			}

			$oModuleController->insertUpdatedLog($version_update_id);
		}

		return new BaseObject(0, 'success_updated');
	}

	/**
	 * @brief Re-generate the cache file
	 */
	function recompileCache()
	{
	}
}
/* End of file editor.class.php */
/* Location: ./modules/editor/editor.class.php */
