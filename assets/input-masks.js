(function () {
  function formatMobile(value) {
    var digits = value.replace(/\D/g, '');
    if (digits.length === 10 && digits.charAt(0) === '3') digits = '0' + digits;
    else if (digits.length === 12 && digits.slice(0, 3) === '923') digits = '0' + digits.slice(2);
    else if (digits.length === 14 && digits.slice(0, 5) === '00923') digits = '0' + digits.slice(4);
    digits = digits.slice(0, 11);
    return digits.length > 4 ? digits.slice(0, 4) + '-' + digits.slice(4) : digits;
  }

  function formatCnic(value) {
    var digits = value.replace(/\D/g, '').slice(0, 13);
    if (digits.length > 12) return digits.slice(0, 5) + '-' + digits.slice(5, 12) + '-' + digits.slice(12);
    if (digits.length > 5) return digits.slice(0, 5) + '-' + digits.slice(5);
    return digits;
  }

  function digitsBefore(value, position) {
    return value.slice(0, position).replace(/\D/g, '').length;
  }

  function positionAfterDigits(value, count) {
    if (count === 0) return 0;
    var seen = 0;
    for (var i = 0; i < value.length; i++) {
      if (/\d/.test(value.charAt(i)) && ++seen === count) return i + 1;
    }
    return value.length;
  }

  document.querySelectorAll('[data-format-input="pk-mobile"], [data-format-input="pk-cnic"]').forEach(function (input) {
    var format = input.dataset.formatInput === 'pk-mobile' ? formatMobile : formatCnic;
    input.value = format(input.value);
    input.addEventListener('input', function () {
      var oldValue = input.value;
      var caret = input.selectionStart || 0;
      var digitCount = digitsBefore(oldValue, caret);
      var formatted = format(oldValue);
      input.value = formatted;
      var nextCaret = positionAfterDigits(formatted, Math.min(digitCount, formatted.replace(/\D/g, '').length));
      input.setSelectionRange(nextCaret, nextCaret);
    });
  });
})();
