(function($){
	"use strict";

	var default_settings = {
		autoUpload: true,
		dataType: 'json',
		sequentialUploads: true,

		dropZone: '.xefu-dropzone',
		fileList: '.xefu-list',
		controll: '.xefu-controll',
		filelist: '.xefu-list-files ul',
		filelistImages: '.xefu-list-images ul',

		progressbar: '.xefu-progressbar',
		progressbarGraph: '.xefu-progressbar div',
		progressStatus: '.xefu-progress-status',
		progressPercent: '.xefu-progress-percent',

		actSelectedInsertContent : '.xefu-act-link-selected',
		actSelectedDeleteFile : '.xefu-act-delete-selected',
		actDeleteFile : '.xefu-act-delete',
		actSetCover : '.xefu-act-set-cover',

		tmplXeUploaderFileitem : '<li class="xefu-file xe-clearfix" data-file-srl="{{file_srl}}"><span class="xefu-file-name">{{source_filename}}</span><span class="xefu-file-info"><span>{{disp_file_size}}</span><span><input type="checkbox" data-file-srl="{{file_srl}}"> 선택</span></span></li>',
		tmplXeUploaderFileitemImage: '<li class="xefu-file xefu-file-image {{#if cover_image}}xefu-is-cover-image{{/if}}" data-file-srl="{{file_srl}}"><strong class="xefu-file-name">{{source_filename}}</strong><span class="xefu-file-info"><span class="xefu-file-size">{{disp_file_size}}</span><span><img src="{{download_url}}" alt=""></span><span><input type="checkbox" data-file-srl="{{file_srl}}"></span><button class="xefu-act-set-cover" data-file-srl="{{file_srl}}" title="커버이미지로 선택"><i class="xi-check-circle"></i></button></span></li>'
	};

	var _elements = [
		'fileList',
		'actSelectedInsertContent',
		'actSelectedDeleteFile',
		'actDeleteFile',
		'actSetCover',
		'controll',
		'dropZone',
		'filelist',
		'filelistImages',
		'progressbar',
		'progressbarGraph',
		'progressPercent',
		'progressStatus',
	];

	// A cached four-argument transport reports network failures only through jQuery.
	function requestFiles(scope, action, params, success, rejected, failed) {
		function reportFailure() {
			// A forwarding wrapper may also pass the fifth argument.
			if(!failed) return;
			var callback = failed;
			failed = null;
			callback();
		}
		function watchFailure(event, xhr) { xhr.fail(reportFailure); }
		var legacy = failed && scope.exec_json.length < 5;
		if(legacy) $(document).one('ajaxSend', watchFailure);
		try {
			scope.exec_json(action, params, success, rejected, reportFailure);
		} finally {
			if(legacy) $(document).off('ajaxSend', watchFailure);
		}
	}

	// Check only explicit file identifiers. Never rewrite CKEditor source text.
	function sourceUsesSelection(sequence, files) {
		if(!window.CKEDITOR || !CKEDITOR.instances || typeof _getCkeInstance !== 'function') return false;
		try {
			var editor = _getCkeInstance(sequence);
			if(!editor || editor.mode !== 'source' || editor.status === 'destroyed' ||
				CKEDITOR.instances[editor.name] !== editor || typeof editor.getData !== 'function') return false;
			var source = editor.getData();
			if(typeof source !== 'string') return false;
			var selected = {};
			$.each(files, function(i, srl) { selected[srl] = true; });
			var token = /(?:^|\s)data-file-srl\s*=\s*(?:"([0-9]+)"|'([0-9]+)'|([0-9]+))(?=[\s\/>]|$)/gi;
			var match;
			while((match = token.exec(source))) {
				if(selected[match[1] || match[2] || match[3]] === true) return true;
			}
		} catch(e) {
			if(window.console && window.console.warn) window.console.warn(e);
		}
		return false;
	}

	// Attachment deletion also works without a visual editor document.
	function removeDeletedImages(sequence, removed) {
		if(typeof _getCkeInstance !== 'function') return;
		try {
			var editor = _getCkeInstance(sequence);
			if(!editor || editor.status === 'destroyed') return;
			if(!editor.document || editor.mode === 'source') {
				if(typeof editor.once === 'function') {
					editor.once('mode', function() { removeDeletedImages(sequence, removed); });
				}
				return;
			}
			if(typeof editor.document.find !== 'function') return;
			var img = editor.document.find('img');
			for(var i = img.count() - 1; i >= 0; i--) {
				var elItem = img.getItem(i);
				if(removed[elItem.getAttribute('data-file-srl')] !== true) continue;
				var elParent = elItem.getParent();
				if(elParent.getChildCount() === 1 && elParent.is && !elParent.is('body')) {
					elParent.remove();
				} else {
					elItem.remove();
				}
			}
		} catch(e) {
			// An editor adapter must not interrupt the file list refresh.
			if(window.console && window.console.warn) window.console.warn(e);
		}
	}

	var XeUploader = xe.createApp('XeUploader', {
		settings: {},
		init : function() {
		},
		deactivate: function() {
		},
		createInstance: function(containerEl, opt) {
			var self = this;
			var $container = containerEl;
			var data = $container.data();

			$.extend(data, {
				files: {},
				selected_files: {},
				settings: {},
				last_selected_file: null,
			});

			var currentEnforce_ssl = window.enforce_ssl;
			if(location.protocol == 'https:') { window.enforce_ssl = true; }

			var settings = {
				url: request_uri
				.setQuery('module', 'file')
				.setQuery('act', 'procFileUpload')
				.setQuery('mid', window.current_mid),
				formData: {
					"editor_sequence": data.editorSequence,
					"upload_target_srl" : data.uploadTargetSrl,
					"mid" : window.current_mid,
					"act": 'procFileUpload'
				},
				dropZone: $container,
				add: function(e, d) {
					var dfd = jQuery.Deferred();

					$.each(d.files, function(index, file) {
						if(data.settings.maxFileSize <= file.size) {
							dfd.reject();
							alert(window.xe.msg_exceeds_limit_size);
							return false;
						}
						dfd.resolve();
					});

					dfd.done(function(){
						d.submit();
					});
				},
				done: function(e, res) {
					var result = res.response().result;
					var temp_code = '';

					if(!result) return;

					if(!jQuery.isPlainObject(result)) result = jQuery.parseJSON(result);

					if(!result) return;

					if(result.error == 0) {
						if(/\.(jpe?g|png|gif)$/i.test(result.source_filename)) {
							temp_code += '<img src="' + window.request_uri + result.download_url + '" alt="' + result.source_filename + '" editor_component="image_link" data-file-srl="' + result.file_srl + '" />';
							temp_code += "\r\n<p><br></p>\r\n";
						}

						_getCkeInstance(settings.formData.editor_sequence).insertHtml(temp_code, "unfiltered_html");
					} else {
						alert(result.message);
					}
				},
				stop: function() {
					self.loadFilelist($container);
				},
				start: function() {
					data.settings.progressbarGraph.width(0);
					data.settings.progressStatus.show();
					data.settings.progressbar.show();
				},
				progressall: function (e, d) {
					var progress = parseInt(d.loaded / d.total * 100, 10);
					data.settings.progressbarGraph.width(progress+'%');
					data.settings.progressPercent.text(progress+'%');

					if(progress >= 100) {
						data.settings.progressbar.delay(3000).slideUp();
						data.settings.progressStatus.delay(3000).slideUp();
					}
				}
			};
			// Without the virtual site, the module is searched in the main site. If mid is the same as vid, mid alone finds the site
			if(window.xeVid && window.xeVid.toLowerCase() !== String(window.current_mid).toLowerCase()) settings.formData.vid = window.xeVid;
			window.enforce_ssl = currentEnforce_ssl;


			data.settings = $.extend({} , default_settings, settings, opt || {});
			$container.data(data);

			$.each(_elements, function(idx, val) {
				if(typeof data.settings[val] === 'string') data.settings[val] = $container.find(data.settings[val]);
			});

			var INS = $container.fileupload(data.settings)
			.prop('disabled', !$.support.fileInput)
			.parent()
			.addClass($.support.fileInput ? undefined : 'disabled');

			$container.data('xefu-instance', this);

			// 파일 목록 불러오기
			this.loadFilelist($container);

			// 본문 삽입
			data.settings.actSelectedInsertContent.on('click', function() {
				self.insertToContent($container);
			});

			// 파일 삭제
			data.settings.actSelectedDeleteFile.on('click', function() {
				self.deleteFile($container);
			});

			// finderSelect
			var fileselect = data.settings.fileList.finderSelect({children:"li", enableDesktopCtrlDefault:true});
			data.settings.fileList.on("mousedown", 'img', function(e){ e.preventDefault(); });

			fileselect.finderSelect('addHook','highlight:after', function(el) {
				el.find('input').prop('checked', true);
				var selected = data.settings.fileList.find('input:checked');
				data.selected_files = selected;
			});

			fileselect.finderSelect('addHook','unHighlight:after', function(el) {
				el.find('input').prop('checked', false);
				var selected = data.settings.fileList.find('input:checked');
				data.selected_files = selected;
			});

			fileselect.on("click", ":checkbox", function(e){
				e.preventDefault();
			});

			fileselect.on("click", ".xefu-act-set-cover", function(e){
				e.preventDefault();
				self.setCover($container, e.currentTarget);
			});


			$(document).bind('dragover', function (e) {
				var timeout = window.dropZoneTimeout,
				dropZone = data.settings.dropZone;

				if (!timeout) {
					dropZone.addClass('in');
				} else {
					clearTimeout(timeout);
				}

				var found = false,
				node = e.target;

				do {
					if (node === dropZone[0]) {
						found = true;
						break;
					}
					node = node.parentNode;
				} while (node != null);

				if (found) {
					dropZone.addClass('hover');
				} else {
					dropZone.removeClass('hover');
				}

				window.dropZoneTimeout = setTimeout(function () {
					window.dropZoneTimeout = null;
					dropZone.removeClass('in hover');
				}, 100);
			});

			$container.data(data);
		},
		done: function() {
			// this.loadFilelist();
		},
		selectAllFiles: function() {},
		selectImageFiles: function() {},
		selectNonImageFiles: function() {},
		unselectAllFiles: function() {},
		unselectImageFiles: function() {},
		unselectNonImageFiles: function() {},

		insertToContent: function($container) {
			var self = this;
			var temp_code = '';
			var data = $container.data();

			$.each(data.selected_files, function(idx, file) {
				var file_srl = $(file).data().fileSrl;
				var fileinfo = data.files[file_srl];

				if(!fileinfo || (data.deletingFiles && data.deletingFiles[file_srl])) return;

				if(/\.(jpe?g|png|gif)$/i.test(fileinfo.download_url)) {
					if(fileinfo.download_url.indexOf('http://')!=-1 || fileinfo.download_url.indexOf('https://')!=-1) {
						temp_code += '<img src="' + fileinfo.download_url + '" alt="' + fileinfo.source_filename + '" editor_component="image_link" data-file-srl="' + fileinfo.file_srl + '" />';
					}
					else {
						temp_code += '<img src="' + window.request_uri + fileinfo.download_url + '" alt="' + fileinfo.source_filename + '" editor_component="image_link" data-file-srl="' + fileinfo.file_srl + '" />';
					}
					temp_code += "\r\n<p><br></p>\r\n";
				} else {
					temp_code += '<a href="' + window.request_uri + fileinfo.download_url + '" data-file-srl="' + fileinfo.file_srl + '">' + fileinfo.source_filename + "</a>\n";
				}

			});

			if(temp_code) _getCkeInstance(data.editorSequence).insertHtml(temp_code, "unfiltered_html");
		},
		/**
		 * 지정된 하나의 파일 또는 다중 선택된 파일 삭제
		 */
		deleteFile: function($container, file_srl) {
			var self = this;
			var file_srls = [];
			var data = $container.data();
			if(data.retryFileList) return data.retryFileList();
			if(!file_srl)
			{
				$.each(data.selected_files, function(idx, file) {
					if(!file) return;

					var file_srl = $(file).data().fileSrl;

					file_srls.push(file_srl);
				});
			}
			else
			{
				file_srls.push(file_srl);
			}

			if(!file_srls.length || data.deletingFiles) return;
			if(sourceUsesSelection(data.editorSequence, file_srls)) {
				alert(data.deleteInVisualMode || 'A selected file is used in the content. No files were deleted. Switch to visual mode and try again.');
				return;
			}
			data.deletingFiles = {};
			$.each(file_srls, function(i, srl) { data.deletingFiles[srl] = true; });
			function finish() { delete data.deletingFiles; }

			// An interrupted response may still mean the delete was committed.
			function refresh() {
				delete data.retryFileList;
				data.fileListVersion = (data.fileListVersion || 0) + 1;
				self.loadFilelist($container, function(remaining) {
					var removed = {};
					try {
						$.each(file_srls, function(idx, srl){
							if(remaining[srl]) return;
							removed[srl] = true;
							delete data.files[srl];
							data.settings.fileList.find('li[data-file-srl=' + srl + ']').remove();
						});
						data.selected_files = data.settings.fileList.find('input:checked');
					} finally {
						finish();
					}
					if(!$.isEmptyObject(removed)) removeDeletedImages(data.editorSequence, removed);
				}, function() { data.retryFileList = refresh; });
			}

			var params = {file_srls: file_srls.join(','), editor_sequence: data.editorSequence};
			requestFiles(window, 'file.procFileDelete', params, refresh, finish, refresh);
		 },
		/**
		 * 파일 목록 갱신
		 */
		loadFilelist: function($container, onList, onError) {
			var self = this;
			var data = $container.data();
			var obj = {};
			obj.mid = window.current_mid;
			obj.editor_sequence = data.editorSequence;

			var version = data.fileListVersion;
			requestFiles($, 'file.getFileList', obj, function(res){
				if(version !== data.fileListVersion) return;
				if(!res || (!$.isArray(res.files) && res.files !== '')) {
					if(onError) onError();
					return;
				}
				if(onList) {
					var remaining = {};
					$.each(res.files || [], function(i, file) { remaining[file.file_srl] = true; });
					onList(remaining);
				}
				data.uploadTargetSrl = res.upload_target_srl;
				editorRelKeys[data.editorSequence].primary.value = res.upload_target_srl;
				data.uploadTargetSrl = res.uploadTargetSrl;

				// @TODO 정리
				$container.find('.allowed_filetypes').text(res.allowed_filetypes);
				$container.find('.allowed_filesize').text(res.allowed_filesize);
				$container.find('.allowed_attach_size').text(res.allowed_attach_size);
				$container.find('.attached_size').text(res.attached_size);
				$container.find('.file_count').text(res.files.length);

				var tmpl_fileitem = data.settings.tmplXeUploaderFileitem;
				var tmpl_fileitem_image = data.settings.tmplXeUploaderFileitemImage;
				var template_fileimte = Handlebars.compile(tmpl_fileitem);
				var template_fileimte_image = Handlebars.compile(tmpl_fileitem_image);
				var result_image = [];
				var result = [];

				// 첨부된 파일이 없으면 감춤
				if(!res.files.length) {
					data.settings.fileList.hide();
					data.settings.controll.hide();
					return;
				}

				// 이미지와 그외 파일 분리
				$.each(res.files, function (index, file) {
					if(data.files[file.file_srl]) return;

					data.files[file.file_srl] = file;
					$container.data(data);

					if(/\.(jpe?g|png|gif)$/i.test(file.source_filename)) {
						result_image.push(template_fileimte_image(file));
					}
					else
					{
						result.push(template_fileimte(file));
					}
				});

				// 파일 목록
				data.settings.filelistImages.append(result_image.join(''));
				data.settings.filelist.append(result.join(''));

				// 컨트롤, 리스트 표시
				data.settings.controll.show()
				data.settings.fileList.show();
			}, onError, onError);
		},
		setCover: function($container, selected_el) {
			var data = $container.data();
			var $el = $(selected_el);
			var file_srl = $el.data().fileSrl;

			exec_json('file.procFileSetCoverImage', {'file_srl' : file_srl, 'mid' : window.current_mid, 'editor_sequence' : data.editorSequence}, function(res) {
				if(res.error != 0) return;

				data.settings.filelistImages.find('li').removeClass('xefu-is-cover-image');
				var $parentLi = $el.closest('li');

				if(res.is_cover == 'N') {

				$parentLi.removeClass('xefu-is-cover-image');

				} else if(res.is_cover == 'Y') {

				$parentLi.addClass('xefu-is-cover-image');

				}

			});
		}
	});

	// Shortcut function in jQuery
	$.fn.xeUploader = function(opts) {
		var u = new XeUploader();

		if(u) {
			xe.registerApp(u);
			u.createInstance(this.eq(0), opts);
		}

		return u;
	};
})(jQuery);



