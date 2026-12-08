const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../../Web/scripts/reservationPopup.js'), 'utf8');

const HOVER_DELAY_MS = 700;
const HIDE_DELAY_MS = 300;

/**
 * A DOM element that records its jQuery handlers by event name, with an optional namespace.
 */
function element() {
  return { handlers: [], data: {}, attributes: {}, tooltip: null };
}

function trigger(el, type) {
  el.handlers.filter((h) => h.type === type).forEach((h) => h.handler());
}

/**
 * A Bootstrap tooltip: shown, it inserts its tip element; hidden, it removes it.
 */
function tooltip(el, log) {
  return {
    tip: null,
    content: el.attributes['data-bs-title'],
    show() {
      this.tip = element();
      this.tip.isConnected = true;
      log.push('show');
      trigger(el, 'inserted.bs.tooltip');
    },
    hide() {
      if (this.tip) {
        this.tip.isConnected = false;
      }
      log.push('hide');
    },
    dispose() {
      el.tooltip = null;
      log.push('dispose');
    },
    setContent(content) {
      this.content = content['.tooltip-inner'];
      log.push('setContent');
    },
  };
}

function setUp(t) {
  t.mock.timers.enable({ apis: ['setTimeout'] });

  const log = [];
  const requests = [];

  const $ = function (target) {
    // like jQuery, accepts an element or a wrapped element
    const el = target.element || target;
    const wrapper = {
      element: el,
      0: el,
      on(events, handler) {
        const [type, namespace] = events.split('.reservationPopup');
        el.handlers.push({ type, namespace: namespace === undefined ? null : 'reservationPopup', handler });
        return wrapper;
      },
      off(namespace) {
        el.handlers = el.handlers.filter((h) => '.' + h.namespace !== namespace);
        return wrapper;
      },
      attr(name, value) {
        el.attributes[name] = value;
        return wrapper;
      },
      data(key, value) {
        if (value === undefined) {
          return el.data[key];
        }
        el.data[key] = value;
        return wrapper;
      },
      tooltip(option) {
        if (option === 'show') {
          el.tooltip.show();
        } else if (option === 'dispose') {
          el.tooltip?.dispose();
        } else {
          el.tooltip = tooltip(el, log);
        }
        return wrapper;
      },
    };
    wrapper.attachReservationPopup = $.fn.attachReservationPopup;
    return wrapper;
  };
  $.fn = {};
  $.ajax = function (options) {
    const request = { options, done: null, fail: null, always: null, aborted: false };
    const deferred = {
      done(callback) {
        request.done = callback;
        return deferred;
      },
      fail(callback) {
        request.fail = callback;
        return deferred;
      },
      always(callback) {
        request.always = callback;
        return deferred;
      },
      abort() {
        request.aborted = true;
      },
    };
    requests.push(request);
    return deferred;
  };

  const bootstrap = { Tooltip: { getInstance: (el) => el.tooltip } };
  vm.runInNewContext(script, {
    $,
    bootstrap,
    setTimeout: (...args) => setTimeout(...args),
    clearTimeout: (id) => clearTimeout(id),
  });

  const reservation = element();
  $(reservation).attachReservationPopup('REF-1');

  return {
    reservation,
    log,
    requests,
    tick: (ms) => t.mock.timers.tick(ms),
    respond(html) {
      const request = requests[requests.length - 1];
      request.done(html);
      request.always();
    },
  };
}

/**
 * Hovers the reservation until its details are loaded and shown.
 */
function openPopup(page) {
  trigger(page.reservation, 'mouseenter');
  page.tick(HOVER_DELAY_MS);
  page.respond('<a href="https://example.org">details</a>');

  return page.reservation.tooltip;
}

test('the popup opens with the loaded details after the hover delay', (t) => {
  const page = setUp(t);

  trigger(page.reservation, 'mouseenter');
  page.tick(HOVER_DELAY_MS - 1);
  assert.deepEqual(page.log, []);

  page.tick(1);
  assert.equal(page.reservation.tooltip.content, 'Loading...');
  assert.equal(page.requests[0].options.data.id, 'REF-1');

  page.respond('<b>details</b>');
  assert.equal(page.reservation.tooltip.content, '<b>details</b>');
  assert.deepEqual(page.log, ['show', 'setContent']);
});

test('the popup stays open while the pointer moves from the reservation onto it', (t) => {
  const page = setUp(t);
  const popup = openPopup(page);

  trigger(page.reservation, 'mouseleave');
  page.tick(HIDE_DELAY_MS - 1);
  trigger(popup.tip, 'mouseenter');
  page.tick(HIDE_DELAY_MS * 10);

  assert.equal(popup.tip.isConnected, true);
  assert.ok(!page.log.includes('hide'));
});

test('the popup closes once the pointer leaves it', (t) => {
  const page = setUp(t);
  const popup = openPopup(page);

  trigger(page.reservation, 'mouseleave');
  trigger(popup.tip, 'mouseenter');
  trigger(popup.tip, 'mouseleave');
  page.tick(HIDE_DELAY_MS);

  assert.equal(popup.tip.isConnected, false);
});

test('the popup stays open when the pointer goes back from it to the reservation', (t) => {
  const page = setUp(t);
  const popup = openPopup(page);

  trigger(page.reservation, 'mouseleave');
  trigger(popup.tip, 'mouseenter');
  trigger(popup.tip, 'mouseleave');
  trigger(page.reservation, 'mouseenter');
  page.tick(HOVER_DELAY_MS * 2);

  assert.equal(popup.tip.isConnected, true);
  assert.deepEqual(page.log, ['show', 'setContent']);
});

test('the popup closes when the pointer leaves the reservation elsewhere', (t) => {
  const page = setUp(t);
  const popup = openPopup(page);

  trigger(page.reservation, 'mouseleave');
  page.tick(HIDE_DELAY_MS);

  assert.equal(popup.tip.isConnected, false);
});

test('leaving the reservation before the details load cancels the request', (t) => {
  const page = setUp(t);

  trigger(page.reservation, 'mouseenter');
  page.tick(HOVER_DELAY_MS);
  trigger(page.reservation, 'mouseleave');
  page.tick(HIDE_DELAY_MS);

  assert.equal(page.requests[0].aborted, true);
  assert.equal(page.reservation.tooltip.tip.isConnected, false);
});

test('a short hover does not open the popup', (t) => {
  const page = setUp(t);

  trigger(page.reservation, 'mouseenter');
  page.tick(HOVER_DELAY_MS - 1);
  trigger(page.reservation, 'mouseleave');
  page.tick(HOVER_DELAY_MS * 2);

  assert.deepEqual(page.log, []);
  assert.deepEqual(page.requests, []);
});
