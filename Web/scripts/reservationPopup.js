$.fn.attachReservationPopup = function (refNum, detailsUrl) {
  var me = $(this);
  var hoverTimer = null;
  var hideTimer = null;
  var ajaxRequest = null;
  var overTrigger = false;
  var overTip = false;
  var hoverDelayMs = 700;
  // Time for the pointer to cross the gap between the reservation and the popup before the popup closes
  var hideDelayMs = 300;
  var cacheKey = 'reservationPopup' + refNum;

  if (detailsUrl == null) {
    detailsUrl = 'ajax/respopup.php';
  }

  function isHovering() {
    return overTrigger || overTip;
  }

  function tooltipInstance() {
    return bootstrap.Tooltip.getInstance(me[0]);
  }

  function clearTimer(timer) {
    if (timer) {
      clearTimeout(timer);
    }
    return null;
  }

  // The popup stays open while the pointer is over it, so its text can be selected and its links clicked
  function trackTip(tip) {
    $(tip)
      .off('.reservationPopup')
      .on('mouseenter.reservationPopup', function () {
        overTip = true;
        hideTimer = clearTimer(hideTimer);
      })
      .on('mouseleave.reservationPopup', function () {
        overTip = false;
        scheduleHide();
      });
  }

  function showTooltip(content) {
    var instance = tooltipInstance();
    if (instance && instance.tip && instance.tip.isConnected) {
      // Update the open popup in place: rebuilding it would close it under the pointer
      instance.setContent({ '.tooltip-inner': content });
      return;
    }

    if (instance) {
      instance.dispose();
    }
    me.attr('data-bs-toggle', 'tooltip')
      .attr('data-bs-html', 'true')
      .attr('data-bs-custom-class', 'respopup-tooltip')
      .attr('data-bs-title', content)
      .tooltip({
        trigger: 'manual',
        html: true,
        customClass: 'respopup-tooltip',
      })
      .tooltip('show');
  }

  function hide() {
    overTip = false;

    if (ajaxRequest) {
      ajaxRequest.abort();
      ajaxRequest = null;
    }

    var instance = tooltipInstance();
    if (instance) {
      instance.hide();
    }
  }

  function scheduleHide() {
    hideTimer = clearTimer(hideTimer);
    hideTimer = setTimeout(function () {
      hideTimer = null;
      if (!isHovering()) {
        hide();
      }
    }, hideDelayMs);
  }

  me.on('inserted.bs.tooltip', function () {
    var instance = tooltipInstance();
    if (instance && instance.tip) {
      trackTip(instance.tip);
    }
  });

  me.on('mouseenter', function () {
    overTrigger = true;
    hideTimer = clearTimer(hideTimer);

    var instance = tooltipInstance();
    if (instance && instance.tip && instance.tip.isConnected) {
      // Back from the popup: it is still open
      return;
    }

    hoverTimer = clearTimer(hoverTimer);
    hoverTimer = setTimeout(function () {
      hoverTimer = null;
      if (!isHovering()) {
        return;
      }

      var cachedData = me.data(cacheKey);
      if (cachedData != null) {
        showTooltip(cachedData);
        return;
      }

      showTooltip('Loading...');

      ajaxRequest = $.ajax({ url: detailsUrl, data: { id: refNum } })
        .done(function (html) {
          me.data(cacheKey, html);
          if (!isHovering()) {
            return;
          }
          showTooltip(html);
        })
        .fail(function (xhr, status, error) {
          if (status === 'abort' || !isHovering()) {
            return;
          }
          showTooltip(status + ': ' + error);
        })
        .always(function () {
          ajaxRequest = null;
        });
    }, hoverDelayMs);
  });

  me.on('mouseleave', function () {
    overTrigger = false;
    hoverTimer = clearTimer(hoverTimer);
    scheduleHide();
  });
};
