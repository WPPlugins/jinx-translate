/* Jinx Translate admin screens: every block checks for its own markup */
(function () {

  // Settings: API provider rows
  var provider = document.getElementById('jinx_translate_api_provider');
  if (provider) {
    var toggleProvider = function () {
      document.querySelectorAll('.jinx-provider-row').forEach(function (row) {
        row.hidden = row.dataset.provider.split(' ').indexOf(provider.value) === -1;
      });
    };
    provider.addEventListener('change', toggleProvider);
    toggleProvider();
  }

  // Settings: meta fields, mode only when translatable
  document.querySelectorAll('.jinx-meta-toggle').forEach(function (toggle) {
    toggle.addEventListener('change', function () {
      var cell = toggle.closest('tr').querySelector('.jinx-meta-mode');
      cell.toggleAttribute('data-disabled', !toggle.checked);
      cell.querySelectorAll('input').forEach(function (radio) { radio.disabled = !toggle.checked; });
    });
  });

  // Settings: tabs
  (function () {
    var form = document.querySelector('form[action="options.php"]');
    var tabs = document.querySelectorAll('.jinx-tabs .nav-tab');
    var panels = document.querySelectorAll('.jinx-tab');
    if (!form || !tabs.length) {
      return;
    }

    function activate(name, updateUrl) {
      var found = false;
      tabs.forEach(function (tab) {
        var active = tab.dataset.tab === name;
        tab.classList.toggle('nav-tab-active', active);
        tab.setAttribute('aria-current', active ? 'page' : 'false');
        found = found || active;
      });
      if (!found) {
        return activate('general', updateUrl);
      }
      panels.forEach(function (panel) {
        panel.classList.toggle('is-active', panel.dataset.tab === name);
      });
      if (updateUrl) {
        var url = new URL(window.location.href);
        url.searchParams.set('tab', name);
        url.hash = '';
        window.history.replaceState(null, '', url);
      }
      // options.php redirects back to the referer: keep the tab after saving
      var referer = form.querySelector('input[name="_wp_http_referer"]');
      if (referer) {
        var target = new URL(referer.value, window.location.origin);
        target.searchParams.set('tab', name);
        target.searchParams.delete('settings-updated');
        referer.value = target.pathname + target.search;
      }
    }

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function (event) {
        event.preventDefault();
        activate(tab.dataset.tab, true);
      });
    });

    // Initial tab: ?tab=, #tab or an anchor inside a tab (e.g. #jinx-meta-config)
    var initial = new URL(window.location.href).searchParams.get('tab') || 'general';
    var hash = window.location.hash.slice(1);
    if (hash) {
      var target = document.getElementById(hash);
      var panel = target && target.closest('.jinx-tab');
      initial = panel ? panel.dataset.tab : hash;
    }
    document.querySelector('.wrap').classList.add('jinx-tabs-ready');
    activate(initial, false);
  })();

  // XLIFF export: content / post type / ... pickers
  var picks = document.querySelectorAll('.jinx-xliff-pick');
  if (picks.length) {
    var showPick = function (mode) {
      picks.forEach(function (pick) {
        var active = pick.dataset.mode === mode;
        pick.hidden = !active;
        pick.querySelectorAll('input, select').forEach(function (input) {
          if (!input.classList.contains('jinx-xliff-filter')) {
            input.disabled = !active;
          }
        });
      });
    };
    document.querySelectorAll('input[name="mode"]').forEach(function (radio) {
      radio.addEventListener('change', function () { showPick(radio.value); });
    });
    var filter = document.querySelector('.jinx-xliff-filter');
    if (filter) {
      filter.addEventListener('input', function () {
        var term = filter.value.toLowerCase();
        document.querySelectorAll('.jinx-xliff-list label').forEach(function (label) {
          label.hidden = term && label.dataset.title.indexOf(term) === -1;
        });
      });
    }
    showPick('content');
  }

  // Menus: move the language field into the menu settings (WordPress has no hook there)
  var menuField = document.getElementById('jinx-menu-languages');
  var menuSettings = document.querySelector('#update-nav-menu .menu-settings');
  if (menuField && menuSettings) {
    menuSettings.appendChild(menuField);
    menuField.hidden = false;
    var locations = menuField.hasAttribute('data-hide-locations') && menuSettings.querySelector('.menu-theme-locations');
    if (locations) {
      locations.remove();
    }
  }

  // Languages: custom flag from the media library
  var upload = document.getElementById('jinx_upload_flag_btn');
  var remove = document.getElementById('jinx_remove_flag_btn');
  if (upload && remove) {
    var frame;
    var customId = document.getElementById('jinx_flag_custom_id');
    var preview = document.getElementById('jinx_flag_preview');
    upload.addEventListener('click', function (event) {
      event.preventDefault();
      // wp.media loads in the footer as well, so it is looked up on click
      if (!frame) {
        frame = wp.media({ title: upload.dataset.title, button: { text: upload.dataset.button }, multiple: false });
        frame.on('select', function () {
          var attachment = frame.state().get('selection').first().toJSON();
          var img = document.createElement('img');
          img.src = attachment.sizes && attachment.sizes.thumbnail ? attachment.sizes.thumbnail.url : attachment.url;
          img.className = 'jinx-flag-img';
          customId.value = attachment.id;
          preview.replaceChildren(img);
          remove.style.display = '';
        });
      }
      frame.open();
    });
    remove.addEventListener('click', function (event) {
      event.preventDefault();
      customId.value = '';
      preview.replaceChildren();
      remove.style.display = 'none';
    });
  }
})();
