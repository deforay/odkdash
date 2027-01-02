/**
 * Menus, pop-ups and file boxes. They use the markup, the calls and the events of
 * Bootstrap 3 and its Jasny extension, and those styles draw them:
 *   data-toggle="dropdown"                a menu
 *   $('#x').modal('show' | 'hide')        show, shown, hide and hidden .bs.modal
 *   data-dismiss="modal"                  closes the pop-up around it
 *   data-provides="fileinput"             a file box with a preview
 *   $('.x').fileinput('clear')            empties a file box
 */
(function ($) {
  'use strict';

  var FADE_MS = 300;

  // ---- Pop-ups ----

  var popUp = null; // the open one: { element, $backdrop, returnTo }

  // Fires an event that a page can stop. True when the action goes on.
  function allowed($element, name) {
    var event = $.Event(name);
    $element.trigger(event);
    return !event.isDefaultPrevented();
  }

  function showPopUp(element) {
    var $element = $(element);
    if (popUp || !allowed($element, 'show.bs.modal')) {
      return;
    }
    if (element.popUpEnd) {
      element.popUpEnd(); // still fading out from the last time
    }
    var scrollbar = window.innerWidth - document.documentElement.clientWidth;
    popUp = {
      element: element,
      $backdrop: $('<div class="modal-backdrop fade">').appendTo(document.body),
      returnTo: document.activeElement
    };
    $(document.body).css('padding-right', scrollbar > 0 ? scrollbar : '').addClass('modal-open');
    $element.show().scrollTop(0);
    void element.offsetWidth; // so the fade starts from the hidden state
    $element.add(popUp.$backdrop).addClass('in');
    element.popUpTimer = setTimeout(function () {
      if (!element.contains(document.activeElement)) {
        element.focus();
      }
      $element.trigger('shown.bs.modal');
    }, FADE_MS);
  }

  function hidePopUp(element) {
    var $element = $(element);
    if (!popUp || popUp.element !== element || !allowed($element, 'hide.bs.modal')) {
      return;
    }
    var closing = popUp;
    popUp = null;
    $element.add(closing.$backdrop).removeClass('in');
    clearTimeout(element.popUpTimer);
    element.popUpEnd = function () {
      clearTimeout(element.popUpTimer);
      element.popUpEnd = null;
      $element.hide();
      closing.$backdrop.remove();
      if (!popUp) {
        $(document.body).removeClass('modal-open').css('padding-right', '');
        if (closing.returnTo && closing.returnTo.isConnected) {
          closing.returnTo.focus({ preventScroll: true });
        }
      }
      $element.trigger('hidden.bs.modal');
    };
    element.popUpTimer = setTimeout(element.popUpEnd, FADE_MS);
  }

  $.fn.modal = function (action) {
    return this.each(function () {
      action === 'hide' ? hidePopUp(this) : showPopUp(this);
    });
  };

  // ---- Menus ----

  function closeMenus(except) {
    $('[data-toggle="dropdown"]').each(function () {
      if (this !== except && $(this).parent().hasClass('open')) {
        setMenu(this, false);
      }
    });
  }

  function setMenu(toggle, open) {
    $(toggle).attr('aria-expanded', open).parent().toggleClass('open', open)
      .trigger(open ? 'shown.bs.dropdown' : 'hidden.bs.dropdown');
  }

  // Up, Down and Space open a menu. Up and Down then move through its links.
  function moveInMenu(event) {
    var $toggle = $(event.target).closest('[data-toggle="dropdown"]');
    if ($toggle.length && (event.key === ' ' || !$toggle.parent().hasClass('open'))) {
      event.preventDefault();
      $toggle.trigger('click');
      return;
    }
    var $links = $(event.target).closest('.open').children('.dropdown-menu').find('a:visible');
    if (!$links.length || event.key === ' ') {
      return;
    }
    event.preventDefault();
    var now = $links.index(event.target);
    var next = event.key === 'ArrowDown' ? now + 1 : Math.max(now - 1, 0);
    $links.eq(Math.min(next, $links.length - 1)).trigger('focus');
  }

  // ---- File boxes ----

  var fileBox = '[data-provides="fileinput"]';

  function setFileBox($box, hasFile) {
    $box.toggleClass('fileinput-exists', hasFile).toggleClass('fileinput-new', !hasFile);
  }

  function clearFileBox($box) {
    $box.find(':file').val('');
    $box.find('.fileinput-preview').empty().data('saved', '');
    setFileBox($box, false);
  }

  // Takes back the chosen file. The box shows what it showed before, such as the saved picture.
  function dropFile($box) {
    var $preview = $box.find('.fileinput-preview');
    $box.find(':file').val('');
    if ($preview.data('saved') !== undefined) {
      $preview.html($preview.data('saved'));
    }
    setFileBox($box, false);
  }

  function previewFile($box, file) {
    var $preview = $box.find('.fileinput-preview');
    if ($preview.data('saved') === undefined) {
      $preview.data('saved', $preview.html());
    }
    setFileBox($box, true);
    // The line of a box with a fixed height is as high, so its content sits in the middle.
    $preview.css('line-height', $preview[0].style.height);
    if (!/^image\//.test(file.type)) {
      $preview.text(file.name);
      return;
    }
    var reader = new FileReader();
    reader.onload = function () {
      // The user can choose another file, or none, before this one is read.
      if ($box.find(':file')[0].files[0] !== file) {
        return;
      }
      var $image = $('<img alt="">').attr('src', reader.result);
      // A box without a fixed height limits the picture itself, inside its padding and border.
      var limit = parseInt($preview.css('max-height'), 10);
      if (limit) {
        $image.css('max-height', limit - ($preview.outerHeight() - $preview.height()));
      }
      $preview.empty().append($image);
    };
    reader.readAsDataURL(file);
  }

  $.fn.fileinput = function () {
    return this.each(function () {
      clearFileBox($(this));
    });
  };

  // ---- What the user clicks and types ----

  $(document)
    .on('click', '[data-dismiss="modal"]', function (event) {
      event.preventDefault();
      hidePopUp($(this).closest('.modal')[0]);
    })
    // A click beside the pop-up closes it. One that began inside it, such as selecting text, does not.
    // A tap on a touch screen can send the click without a mousedown.
    .on('mousedown', '.modal', function (event) {
      this.pressedInside = event.target !== this;
    })
    .on('click', '.modal', function (event) {
      var beside = event.target === this && !this.pressedInside;
      this.pressedInside = false;
      if (beside) {
        hidePopUp(this);
      }
    })
    .on('click', '[data-toggle="dropdown"]', function (event) {
      event.preventDefault();
      closeMenus(this);
      setMenu(this, !$(this).parent().hasClass('open'));
    })
    .on('click', function (event) {
      if (!$(event.target).closest('[data-toggle="dropdown"]').length) {
        closeMenus();
      }
    })
    .on('click', '[data-trigger="fileinput"]', function () {
      $(this).closest(fileBox).find(':file')[0].click();
    })
    .on('click', '[data-dismiss="fileinput"]', function (event) {
      event.preventDefault();
      var $box = $(this).closest(fileBox);
      dropFile($box);
      $box.find(':file').trigger('change');
    })
    .on('change', fileBox + ' :file', function () {
      var $box = $(this).closest(fileBox);
      this.files.length ? previewFile($box, this.files[0]) : dropFile($box);
    })
    .on('keydown', function (event) {
      if (['ArrowDown', 'ArrowUp', ' '].indexOf(event.key) !== -1) {
        moveInMenu(event);
      }
      if (event.key === 'Escape') {
        if (popUp) {
          hidePopUp(popUp.element);
        }
        var $toggle = $(event.target).closest('.open').children('[data-toggle="dropdown"]');
        closeMenus();
        $toggle.trigger('focus');
      }
    })
    // The keyboard stays in the open pop-up.
    .on('focusin', function (event) {
      if (popUp && event.target !== document && !popUp.element.contains(event.target)) {
        popUp.element.focus();
      }
    });
})(jQuery);
