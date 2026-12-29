/**
 * How the forms show what is missing: a message under each field. When no
 * message can be seen, such as one under a hidden field, an alert says why the
 * form was not sent.
 */
(function () {
  'use strict';

  // The pages fill some fields themselves, such as a generated password or a
  // facility's email address, and that fires no event a listener sees. So a
  // change in the form, or a reply from the server, checks the fields that show
  // a message again.
  function watch(validator) {
    function recheck() {
      setTimeout(function () {
        validator.errors().forEach(function (error) {
          validator.validateField(error.element);
        });
      });
    }
    $(validator.root).off('.formChecks').on('change.formChecks', recheck);
    $(document).off('.formChecks').on('ajaxComplete.formChecks', recheck);
  }

  function afterCheck(errors, now) {
    if (now.reason !== 'validate' || !errors.length) {
      return;
    }
    watch(now.validator);
    var seen = Array.from(now.validator.root.querySelectorAll('.lt-message')).some(function (message) {
      return message.getClientRects().length > 0 && getComputedStyle(message).visibility === 'visible';
    });
    if (!seen) {
      deforayValidator.printError(errors[0].message);
    }
  }

  Litmus.use({
    name: 'odkdash',
    legacy: { display: ['inline', afterCheck] },
    rules: {
      // The pattern the forms always used, which now also takes a plus sign and
      // long endings. A stricter one would refuse addresses saved long ago.
      // Litmus skips a field that holds only spaces, but the server saves them.
      email: {
        skipEmpty: false,
        validate: function (value) {
          return value === '' || /^[\w+-]+(\.[\w+-]+)*@([\w-]+\.)*\w[\w-]{0,66}\.[a-z]{2,63}$/i.test(value);
        }
      }
    }
  });
})();
