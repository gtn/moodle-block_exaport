/* eslint-disable */
var exaportViewEdit;

define(['jquery',
  'jqueryui',
  'block_exaport/touchpunch',
  'core/modal',
  'core/modal_events',
  'core/fragment',
  'core/templates',
  'block_exaport/competence_badges'
], function ($, jqui, jquitp, Modal, modalEvents, Fragment, Templates, CompetenceBadges) {

  var helpDialogue;
  var contextId;
  var templateContext = null;
  var blockEditModal = null;
  var blockEditCtx = null;

  var defaultModalOptions = {
    title: 'test title',
    body: '',
    footer: '',
    large: true,
  };

  function getModalTitle(blockType) {
    var $E = window.block_exaport;
    return blockType ? $E.translate('configureblock_' + blockType) : '';
  }

  var exaportViewEditCreate = function () {

    var viewEdit = {

      resetViewContent: function () {
        // Load stored blocks.
        var blocks = $('form :input[name=blocks]').val();
        if (blocks) {
          blocks = JSON.parse(blocks);
        }
        if (!blocks) {
          // Start with headline.
          blocks = [{
            type: 'headline'
          }];
        }
        var portfolioDesignBlocks = $('.portfolioDesignBlocks');
        portfolioDesignBlocks.empty();
        $.each(blocks, function () {
          generateItem('new', this).appendTo(
            // Wenn vorhanden zur richtigen spalte hinzufügen, sonst immer zur 1ten.
            (this.positionx && portfolioDesignBlocks[this.positionx - 1]) ? portfolioDesignBlocks[this.positionx - 1] : portfolioDesignBlocks[0]
          );
        });
        resetElementStates();
        updateBlockData();
      },

      initAddItems: function (/*title*/) {
        $('#add-items-list .add-item').click(function (event) {
          var $input = $(this).find('input');

          if (!$(event.target).is(':input')) {
            // Toggle checkbox (if the user clicked the div and not the checkbox).
            $input.prop('checked', !$input.prop('checked'));
          }

          if ($input.prop('checked')) {
            $(this).addClass('checked');
          } else {
            $(this).removeClass('checked');
          }
        });
      },

      filterItemsByTag: function () {
        // Clear the search by title.
        $('#filterByTitle').val('');
        $('div.add-item-category').hide();
        $('div.add-item').show();
        $('div.add-item-sub').show();
        $('tr.sharedArtefacts').show();
        var selectedTag = $('.tagfilter').val();
        if (selectedTag != '') {
          $('div.add-item').each(function () {
            var elementTags = $(this).data('tags');
            if (elementTags !== undefined) {
              if (elementTags.indexOf(selectedTag) == -1) {
                $(this).hide();
              }
            } else {
              $(this).hide();
            }
          });
        } else {
          $('div.add-item-category, div.add-item-sub').show();
        }
        // Hide category names if it has no visible artefact.
        $('div.add-item-sub').each(function () {
          if ($(this).find('div.add-item:visible').length == 0) {
            $(this).hide();
          }
        });
        $('div.add-item:visible').each(function () {
          var category_id = $(this).data('category');
          $('div.add-item-category[data-category="' + category_id + '"]').show();
        });
        // List of shared artefacts.
        if ($('div.add-item[data-category="sharedFromUser"]:visible').length == 0) {
          $('tr.sharedArtefacts').hide();
        }
      },

      filterItemsByTitle: function () {
        // Reset filter by tag.
        if ($('.tagfilter').length) {
          $('.tagfilter')[0].selectedIndex = 0;
        }
        var text = $('#blockform #filterByTitle').val().toLowerCase();
        $('div.add-item-category').hide();
        $('div.add-item').show();
        $('div.add-item-sub').show();
        $('tr.sharedArtefacts').show();
        if (text != '') {
          $('div.add-item:visible').each(function () {
            var elementText = $(this).text();
            if (elementText.toLowerCase().indexOf(text) > -1) {
              $(this).show();
            } else {
              $(this).hide();
            }
          });
        } else {
          $('div.add-item-category, div.add-item-sub').show();
        }
        // Hide category names if it has no visible artefact.
        $('div.add-item-sub').each(function () {
          if ($(this).find('div.add-item:visible').length == 0) {
            $(this).hide();
          }
        });
        $('div.add-item:visible').each(function () {
          var category_id = $(this).data('category');
          $('div.add-item-category[data-category="' + category_id + '"]').show();
        });
        // List of shared artefacts.
        if ($('div.add-item[data-category="sharedFromUser"]:visible').length == 0) {
          $('tr.sharedArtefacts').hide();
        }
      },

      clearItemFilters: function () {
        if ($('.tagfilter').length) {
          $('.tagfilter')[0].selectedIndex = 0;
        }
        $('#blockform #filterByTitle').val('');
        exaportViewEdit.filterItemsByTitle();
      },

    }
    return viewEdit;
  };

  function strip_tags(text) {
    var tempDoc = new DOMParser().parseFromString(text, 'text/html');
    return tempDoc.body.textContent || "";
  }

  function checkFields() {
    var ok = true;
    $('#blockform .not-empty-check').each(function () {
      var forInput = $(this).attr('for');
      var input = $('#blockform').find('input[name="' + forInput + '"]');
      if (input.length == 0) {
        $(this).hide();
        return;
      }
      if (input.val().length) {
        $(this).hide();
        return;
      }
      $(this).show();
      input.focus();
      ok = false;
      return false;
    });
    return ok;
  }

  var formSubmitHandlers = {
    personal_information: function (id, item) {
      var data = {};
      data.type = 'personal_information';
      data.id = id;
      data.block_title = $('#block_title').length ? strip_tags($('#block_title').val()) : '';
      var fncheckbox = $('#blockform input[name="fields\[firstname\]"]').first();
      if (fncheckbox !== undefined && fncheckbox.is(':checked')) {
        data.firstname = fncheckbox.val();
      }
      var lncheckbox = $('#blockform input[name="fields\[lastname\]"]').first();
      if (lncheckbox.is(':checked')) {
        data.lastname = lncheckbox.val();
      }
      data.picture = $('form input[name=picture]:checked').val();
      data.email = $('form input[name=email]:checked').val();
      data.text = getEditorContent('id_block_text');
      item.data('portfolio', data);
      generateItem('update', $(item));
    },

    headline: function (id, item) {
      var data = {};
      data.type = 'headline';
      data.id = id;
      data.text = $('#headline').val();
      item.data('portfolio', data);
      generateItem('update', $(item));
    },

    text: function (id, item) {
      var data = {};
      data.type = 'text';
      data.id = id;
      data.block_title = strip_tags($('#block_title').val());
      data.text = getEditorContent('id_block_text');
      item.data('portfolio', data);
    },

    item: function (id, item) {
      var i = 0;
      $('#blockform input.add-item-checkbox:checked').each(function () {
        i++;
        if (i > 1) {
          var clone = $('<li class="item"></li>');
          $(item).after(clone);
          item = clone;
        }
        var data = {};
        data.type = 'item';
        data.itemid = $(this).val();
        item.data('portfolio', data);
        // No generateItem here — saveBlockData/resetViewContent re-renders from server data.
      });
    },

    cv_information: function (id, item) {
      var withFiles = $('#blockform [name="add_withfiles"]').is(':checked') ? 1 : 0;
      var grouping = $('#blockform [name="category_grouping"]').is(':checked');
      var selected = [];
      var groups = {};
      $('#blockform input.add-cvitem-checkbox:checked').each(function () {
        var type = $(this).data('cvtype');
        var section = type.match(/^(goals|skills)/);
        if (grouping) {
          var key = section ? section[1] : type;
          groups[key] = groups[key] || [];
          groups[key].push(section ? type : $(this).val());
        } else {
          selected.push({type: 'cv_information', resume_itemtype: type, itemid: section ? null : $(this).val()});
        }
      });
      Object.keys(groups).forEach(function (key) {
        selected.push({type: 'cv_group', resume_itemtype: key, text: groups[key].join(',')});
      });
      selected.forEach(function (block, index) {
        if (index) {
          item = $('<li class="item"></li>').insertAfter(item);
        }
        block.resume_withfiles = withFiles;
        item.data('portfolio', block);
        generateItem('update', item);
      });
    },

    media: function (id, item) {
      var data = {};
      data.type = 'media';
      data.id = id;
      data.block_title = strip_tags($('#block_title').val());
      data.contentmedia = $('#block_media').val();
      data.width = $('#block_width').val();
      data.height = $('#block_height').val();
      data.create_as_note = $('input[name=create_as_note]:checked').length ? 1 : 0;
      item.data('portfolio', data);
      generateItem('update', $(item));
    },

    badge: function (id, item) {
      var i = 0;
      $('#blockform input[name="add_badges[]"]:checked').each(function () {
        i++;
        if (i > 1) {
          var clone = $(item).clone();
          item.after(clone);
          item = clone;
        }
        var data = {};
        data.type = 'badge';
        data.itemid = $(this).val();
        item.data('portfolio', data);
        generateItem('update', $(item));
      });
    },
  };

  function getEditorContent(elementId) {
    // Sync all editors back to their textareas, then read the textarea.
    // This works regardless of which editor is active (Atto, TinyMCE, Tiny, plain).
    if (typeof tinymce !== 'undefined') {
      tinymce.triggerSave();
    }
    if (typeof tinyMCE !== 'undefined' && tinyMCE !== window.tinymce) {
      tinyMCE.triggerSave();
    }
    if (typeof M !== 'undefined' && M.editor_atto && M.editor_atto.editors) {
      for (var key in M.editor_atto.editors) {
        if (M.editor_atto.editors.hasOwnProperty(key)) {
          M.editor_atto.editors[key].updateOriginal();
        }
      }
    }
    return $('#' + elementId).val();
  }

  function resetElementStates() {
    $('.portfolioOptions li').removeClass('selected');
    $('.portfolioDesignBlocks > li').each(function () {
      $('.portfolioOptions li[itemid=' + $(this).data('portfolio').itemid + ']').addClass('selected');
    });
  }

  function updateBlockData() {
    var blocks = [];
    $('.portfolioDesignBlocks').each(function (positionx) {
      // Immediate li children, because content can have li too.
      $(this).children('li:visible').not('.block-placeholder').each(function (positiony) {
        var data = $(this).data('portfolio');
        if (data && data.type) {
          blocks.push($.extend(data, {
            positionx: positionx + 1,
            positiony: positiony + 1,
          }));
        }
      });
    });

    var input = $('form :input[name=blocks]');
    input.val(JSON.stringify(blocks));
  }

  function generateItem(type, data) {
    var $item;
    if (type == 'new') {
      $item = $('<li></li>');
      $item.data('portfolio', data);
    } else {
      $item = $(data);

      data = $item.data('portfolio');
      if (!data) {
        data = {};
        if ($item.attr('itemid')) {
          data.type = 'item';
          data.itemid = $item.attr('itemid');
        } else {
          data.type = $item.attr('block-type');
          if ($item.attr('text')) {
            data.text = $item.attr('text');
          }
          if ($item.attr('block_title')) {
            data.block_title = $item.attr('block_title');
          }
          if ($item.attr('firstname')) {
            data.firstname = $item.attr('firstname');
          }
          if ($item.attr('lastname')) {
            data.lastname = $item.attr('lastname');
          }
          if ($item.attr('picture')) {
            data.picture = $item.attr('picture');
          }
          if ($item.attr('email')) {
            data.email = $item.attr('email');
          }
        }
        // Store data.
        $item.data('portfolio', data);
      }
    }

    $item.addClass('item');
    $item.css('position', 'relative');
    var $E = window.block_exaport;
    if (data.type == 'item' && data.itemid && data.item) {
      var item_data = data.item;
      var $info = $('<div class="item_info"></div>').appendTo($item.empty());
      // Keep plain-text metadata separate from the server-rendered, sanitized Page content.
      $('<div class="header"></div>').text(item_data.name || $E.translate('viewitem')).appendTo($info);
      if (item_data.category) {
        $('<div class="small text-muted"></div>').text($E.translate('category') + ': ' +
          strip_tags(item_data.category)).appendTo($info);
      }
      if (item_data.link) {
        $('<div></div>').text($E.translate('link') + ': ' + item_data.link).appendTo($info);
      }
      $('<div class="exaport-item-intro"></div>').html(item_data.competences ? '' : item_data.intro || '').appendTo($info);
      $('<span class="exaport-item-compbadge"></span>').html(item_data.compbadge || '').appendTo($info);
      $('<div class="exaport-item-content"></div>').html(item_data.contenthtml || '').appendTo($info);
    } else if (data.type == 'personal_information') {
      var tempString = '<div class="personal_info" style="overflow: hidden;">';
      tempString += '<div class="header">' + $E.translate('personalinformation') + ': </div>';
      tempString += '<div class="picture" style="float:right; position: relative;"></div>';
      tempString += '<div class="name"></div>';
      tempString += '<div class="email"></div>';
      tempString += '<div class="body"></div>';
      tempString += '</div>';
      $item.html(tempString);
      $item.find('div.header').append(document.createTextNode(strip_tags(data.block_title || '')));
      if (data.picture != '' && data.picture != null) {
        $('<img alt="">').attr('src', data.picture).appendTo($item.find('div.picture'));
      }
      $item.find('div.name').text([data.firstname, data.lastname].filter(Boolean).join(' '));
      $item.find('div.email').text(data.email || '');
      $item.find('div.body').append(data.print_text);
    } else if (data.type == 'headline') {
      $item.html('<div class="header view-header"></div>');
      $item.find('.header').html(data.print_text || $E.translate('view_specialitem_headline'));
    } else if (data.type == 'media') {
      var tempString = '<div class="header"></div><div class="body"></div>';
      $item.html(tempString);
      var mediaTitle = strip_tags(data.block_title || '');
      $item.find('div.header').text($E.translate('view_specialitem_media') + (mediaTitle ? ': ' + mediaTitle : ''));
      $item.find('div.body').html(data.print_media || '');
    } else if (data.type == 'badge') {
      if (typeof data.badge == 'undefined') {
        $item.html('loading');
      } else {
        var badge = data.badge;
        var $badge = $('<div class="item_info"></div>').appendTo($item.empty());
        $('<div class="header"></div>').text($E.translate('view_specialitem_badge') + ': ' + badge.name).appendTo($badge);
        var $picture = $('<div class="picture float-end"></div>').appendTo($badge);
        $('<img alt="" width="100" height="100">').attr('src', badge.imageUrl).appendTo($picture);
        $('<div class="body"></div>').html(badge.description).appendTo($badge);
      }
    } else if (data.type === 'cv_information' || data.type === 'cv_group') {
      // The server formats the selection once for editing, reading and printing.
      var group = data.type === 'cv_group';
      var $cv = $('<div>').addClass(group ? 'cv_group' : 'cv_info').appendTo($item.empty());
      var label = $E.translate(group ? 'cvgroup' : 'cvinformation');
      $('<div class="header"></div>').text(label + (data.cvtitle ? ': ' + data.cvtitle : '')).appendTo($cv);
      $('<div class="body"></div>').html(data.cvhtml || '').appendTo($cv);
    } else {
      data.type = 'text';
      $item.html('<div class="header"></div><div class="body"></div>');
      // Collection titles are stored escaped, template titles are plain text.
      var title = templateContext ? data.block_title : strip_tags(data.block_title || '');
      $item.find('.header').text($.trim(title) || $E.translate('view_specialitem_text'));
      $item.find('.body').append(data.print_text);
    }

    // Insert default texts.
    $item.find(':input[default-text]').focus(function () {
      $(this).removeClass('default-text');
      if ($(this).attr('default-text') == $(this).val()) {
        $(this).val('');
      }
    }).blur(function () {
      if (!$.trim($(this).val())) {
        $(this).addClass('default-text');
        $(this).val($(this).attr('default-text'));
      }
    }).blur();

    $item.toggleClass('view-item', data.type !== 'headline');
    var $header = $item.find('div.header').first();
    $header.append('<i class="fa-solid fa-grip-vertical text-muted" aria-hidden="true"></i>');

    if (type == 'new') {
      // No edit button for items, badges and resume items.
      var typesWithoutEditButton = ['item', 'badge', 'cv_information', 'cv_group'];
      if (typesWithoutEditButton.indexOf(data.type) === -1) {
        $('<button type="button" class="btn btn-link edit"><i class="fa-solid fa-pen-to-square"></i></button>')
          .attr('title', $E.translate('edit')).appendTo($item).click(editItemClick);
      }
    } else {
      $item.append('<a class="unsaved" title="This block was not saved"><span>Unsaved</span></a>');
    }
    $('<button type="button" class="btn btn-link delete text-danger"><i class="fa-regular fa-trash-can"></i></button>')
      .attr('title', $E.translate('delete')).appendTo($item).click(deleteItemClick);
    $item.find('input:not(:button), textarea').change(function () {
      $item.data('portfolio').text = $(this).val();
    });
    updateBlockData();
    // Unshared blocks.
    if (data.unshared == 1) {
      $item.find('div.item_info').addClass('unshared_block');
      $('<span class="unshared_message"></span>').text($E.translate('share_summary_none')).appendTo($header);
    }

    // update fontawesome icons
    CompetenceBadges.initialise($item);

    return $item;
  }

  // Click on 'delete' block.
  function deleteItemClick() {
    $(this).parents('.item').remove();
    resetElementStates();
    updateBlockData();
  }

  function saveBlockData(submitter, textEditor) {
    // Ensure the hidden blocks input reflects the current DOM state.
    updateBlockData();

    var data = $('form#view_edit_form').serializeArray();
    data.push({name: 'ajax', value: 1});

    if (submitter && submitter.name) {
      data.push({name: 'clicked_button', value: submitter.name});
    }
    showPreloadinator($('#view-preview'), '', true);
    return $.ajax({
      url: document.location.href,
      type: 'POST',
      data: data,
      dataType: 'json',
      error: function (xhr) {
        hidePreloadinator($('#view-preview'), '');
        require(['core/notification'], function(Notification) { Notification.exception(xhr); });
      },
      success: function (data) {
        var scrollTop = $(window).scrollTop();
        if (data.error) {
          hidePreloadinator($('#view-preview'), '');
          require(['core/notification'], function(Notification) { Notification.alert('', data.error); });
          return;
        }
        if (textEditor && textEditor === blockEditCtx) {
          textEditor.saved = true;
          blockEditModal.hide();
        }
        $('form :input[name=blocks]').val(data.blocks);
        exaportViewEdit.resetViewContent();
        hidePreloadinator($('#view-preview'), '');
        $(window).scrollTop(scrollTop);
      }
    });
  }

  /**
   * Load a block edit form via Moodle's Fragment API.
   * The Fragment API properly captures and delivers editor initialization JS.
   */
  async function loadBlockEditFragment(blockType, itemId, item) {
    var fragmentParams = {
      type_block: blockType,
      item_id: itemId,
    };
    if (templateContext) {
      fragmentParams.templateid = templateContext.templateid;
      fragmentParams.courseid = templateContext.courseid;
      fragmentParams.block = JSON.stringify(item.data('portfolio') || {});
    } else {
      fragmentParams.viewid = $('form :input[name=viewid]').val();
      fragmentParams.draft_itemid = $('form :input[name=draft_itemid]').val();
    }

    var fragmentPromise = Fragment.loadFragment(
      'block_exaport',
      templateContext ? 'view_template_blockedit' : 'blockedit',
      contextId,
      fragmentParams
    );

    blockEditCtx = {
      blockType: blockType,
      itemId: itemId,
      item: item,
      isNew: templateContext ? !item.hasClass('item') : !(itemId > 0),
      saved: false,
    };

    if (!blockEditModal) {
      blockEditModal = await Modal.create(defaultModalOptions);
      blockEditModal.getRoot().on(modalEvents.shown, function () {
        if (blockEditCtx) {
          hidePreloadinator(blockEditCtx.item, blockEditCtx.isNew ? '.blocktype' : '');
        }
      });
      blockEditModal.getRoot().on(modalEvents.hidden, function () {
        blockEditModal.setBody('');
        if (blockEditCtx && blockEditCtx.isNew && !blockEditCtx.saved) {
          $(blockEditCtx.item).remove();
          updateBlockData();
        }
        blockEditCtx = null;
      });
      blockEditModal.getRoot().on('submit', '#blockform', function (e) {
        e.preventDefault();
        if (!checkFields()) {
          return;
        }
        var ctx = blockEditCtx;
        var submitter = e.originalEvent.submitter;
        var handler = formSubmitHandlers[ctx.blockType];
        var original = ctx.item.data('portfolio');
        if (handler) {
          handler(ctx.itemId, ctx.item);
        }
        if (ctx.blockType === 'text' && !templateContext) {
          // Keep the text editable on validation errors. Only the request needs the proposed changes.
          var buttons = $(this).find(':submit').prop('disabled', true);
          saveBlockData(submitter, ctx).always(function () {
            buttons.prop('disabled', false);
          });
          ctx.item.data('portfolio', original || null);
          updateBlockData();
          return;
        }
        ctx.saved = true;
        blockEditModal.hide();
        saveBlockData(submitter);
      });
      blockEditModal.getRoot().on('click', '#cancel_list', function () {
        blockEditModal.hide();
      });
    }

    blockEditModal.setTitle(getModalTitle(blockType));
    blockEditModal.setBody(fragmentPromise);
    blockEditModal.show();
  }

  function editItemClick() {
    var item = $(this).parent();
    var block = item.data('portfolio');
    showPreloadinator(item, '', false);
    loadBlockEditFragment(block.type, block.id || 0, item);
  }

  // Main function -> will be started on page load.
  var initContentEdit = function () {

    exaportViewEdit = exaportViewEditCreate();
    exaportViewEdit.resetViewContent();

    var droppedItem = null;
    $(".portfolioDesignBlocks").sortable({
      beforeStop: function (event, ui) {
        // ui.item here is the actual element placed in the sortable.
        // In receive, ui.item may reference the original draggable instead.
        droppedItem = ui.item;
      },
      receive: function (e, ui) {
        // Get ajax only for item from the top block.
        var uiattr = $(ui.item[0]).closest('ul').prop("className");
        if (uiattr.search("portfolioDesignBlocks") == -1) {
          var blockType = ui.item.attr('block-type');

          loadBlockEditFragment(blockType, 0, droppedItem);

          $('body').on('change keydown paste input', '#filterByTitle', exaportViewEdit.filterItemsByTitle);
          updateBlockData();
        }
      },
      update: function (e, ui) {
        updateBlockData();
      },
      handle: '.header',
      placeholder: "block-placeholder",
      forcePlaceholderSize: true,
      connectWith: ['.portfolioDesignBlocks'],
    });
    $(".portfolioOptions").sortable({
      connectWith: ['.portfolioDesignBlocks'],
      placeholder: "block-placeholder",
      forcePlaceholderSize: true,
      stop: function (e, ui) {
        // Listenelemente zurücksetzen.
        resetElements();
      }
      /*
      remove: function(e, ui){
          console.log(ui);
          console.log(ui.element.html());
          // ui.item.after(ui.placeholder.clone().css('visibility', ''));
          console.log('remove');
      }
      */
    });
    $(".portfolioElement").draggable({
      connectToSortable: '.portfolioDesignBlocks',
      placeholder: ".block-placeholder",
      forcePlaceholderSize: true,
      helper: "clone",
      stop: function (e, ui) {
        showPreloadinator($(ui.helper), '', false);
      }
    });
    $('body').on('click', '[data-toggle="gtn-help-modal"]', function (e) {
      e.preventDefault();
      var trigger = $(this);
      var title = $(this).attr('data-title');
      var content = $(this).attr('data-content');
      if (helpDialogue) {
        helpDialogue.setTitle(title);
        helpDialogue.setBody(content);
        helpDialogue.show();
      } else {
        Modal.create({
          title: title,
          body: content,
          footer: '',
        }).then(function (modal) {
          helpDialogue = modal;
          helpDialogue.setTitle(title);
          helpDialogue.setBody(content);
          // Display the modal.
          helpDialogue.show();
        });
      }
    });


  } // End initContentEdit.

  function showPreloadinator(element, tohide, fixedposition) {
    var id = 'preloader' + $.now();
    var preloadinatorTemplate = '<div id="' + id + '" class="preloader ' + (fixedposition ? 'preloader-fixed' : '') + ' js-preloader flex-center">' +
      '<div class="dots">' +
      '<div class="dot"></div>' +
      '<div class="dot"></div>' +
      '<div class="dot"></div>' +
      '</div>' +
      '</div>';
    if (tohide != '') {
      element.find(tohide).hide();
    }
    element.append(preloadinatorTemplate);
    // hide element on very long requests
    setTimeout(function () { $('#' + id).remove(); }, 15000);

  } // End showPreloadinator

  function hidePreloadinator(element, toshow) {
    if (toshow != '') {
      $(element).find('.blocktype').show();
    }
    $(element).find('.preloader').remove();
  } // End hidePreloadinator


  // MAIN code of MODULE.
  return {
    initialise: function (_contextId, _templateContext) {
      contextId = _contextId;
      templateContext = _templateContext || null;
      if (templateContext) {
        window.block_exaport.setTranslations(templateContext.strings);
      }
      initContentEdit();
      if (templateContext) {
        var originalBlocks = $('form :input[name=blocks]').val();
        var submitting = false;
        $('#view_edit_form').on('submit', function() { submitting = true; updateBlockData(); });
        window.addEventListener('beforeunload', function(event) {
          if (!submitting && $('form :input[name=blocks]').val() !== originalBlocks) {
            event.preventDefault();
            event.returnValue = '';
          }
        });
      }
    },
  };

});
