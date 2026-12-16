/* Gateway settings page: fills "Payment method" with the methods of the store (on load, after
   Environment or API token changes, and when the dropdown is opened with an old list) and hides
   the token in Demo. Without a valid token only "Customer choice" is left. */
(function () {
  var status = document.getElementById('hexpay-methods'), row = status && status.closest('tr'),
      table = row && row.closest('table');
  if (!table) { return; }
  var find = function (name) { return table.querySelector('[name*="' + name + '"]'); },
      select = find('paymentMethod'), env = find('environment'), token = find('apiToken');
  if (!select || !env || !token) { return; }

  function toggleToken() { token.closest('tr').style.display = env.value === 'demo' ? 'none' : ''; }
  env.addEventListener('change', toggleToken);
  toggleToken();

  var CHOICE = 'customer_choice', FRESH_MS = 60000, loadedAt = 0, request = 0, loading = false,
      wanted = select.value; // the admin's choice, restored when a valid token is back

  // keep: label suffix of the admin's choice when it is not among the methods; null drops it.
  function render(methods, keep) {
    var options = [{ value: CHOICE, label: 'Customer choice' }].concat(methods),
        has = function (value) { return options.some(function (o) { return o.value === value; }); };
    if (!has(wanted) && keep !== null) {
      options.push({ value: wanted, label: wanted.replace(':', ' · ') + keep });
    }
    var selected = has(wanted) ? wanted : CHOICE;
    var same = options.length === select.options.length && options.every(function (o, i) {
      return select.options[i].value === o.value && select.options[i].text === o.label;
    });
    if (same) { return; } // do not touch a list that may be open
    select.options.length = 0;
    options.forEach(function (o) { select.add(new Option(o.label, o.value, false, o.value === selected)); });
  }

  function load() {
    var id = ++request, body = new URLSearchParams();
    body.set('environment', env.value);
    // An untouched field is empty or masked by WHMCS: the server then uses the saved token.
    if (token.value === token.defaultValue) { body.set('saved', '1'); } else { body.set('token', token.value); }
    loading = true;
    if (!loadedAt) { render([], ''); }
    status.textContent = 'Loading the methods of your store…';
    fetch(status.getAttribute('data-url'), {
      method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (r) {
      return r.json();
    }).then(function (data) {
      if (id !== request) { return; } // a newer request is running
      loading = false;
      if (data.methods) {
        loadedAt = Date.now();
        render(data.methods, ' (not enabled)');
        status.textContent = data.methods.length ? '' : 'Your store has no enabled payment methods. Add one in the Hex Pay bot.';
      } else {
        if (data.error === 'token') { loadedAt = 0; render([], null); }
        status.textContent = data.message || 'Could not load the methods of your store.';
      }
    }).catch(function () {
      if (id !== request) { return; }
      loading = false;
      status.textContent = 'Could not load the methods of your store.';
    });
  }
  function reload() { loadedAt = 0; load(); }

  env.addEventListener('change', reload);
  token.addEventListener('change', reload);
  select.addEventListener('change', function () { wanted = select.value; });
  select.addEventListener('focus', function () {
    if (!loading && Date.now() - loadedAt > FRESH_MS) { load(); }
  });
  load();
})();
