(function () {
  'use strict';

  var cfg = window.comptafecCheckout || {};

  function normalizeDigits(val) {
    return String(val || '').replace(/\D+/g, '');
  }

  function luhnCheck(digits) {
    var sum = 0;
    var alt = false;
    for (var i = digits.length - 1; i >= 0; i--) {
      var n = parseInt(digits.charAt(i), 10);
      if (isNaN(n)) return false;
      if (alt) {
        n *= 2;
        if (n > 9) n -= 9;
      }
      sum += n;
      alt = !alt;
    }
    return sum % 10 === 0;
  }

  function isValidSirenOrSiret(digits) {
    if (digits.length === 9) {
      return luhnCheck(digits);
    }
    if (digits.length === 14) {
      if (digits.indexOf('356000000') === 0) {
        var sum = 0;
        for (var i = 0; i < 14; i++) {
          sum += parseInt(digits.charAt(i), 10);
        }
        return sum % 5 === 0 || luhnCheck(digits);
      }
      return luhnCheck(digits);
    }
    return false;
  }

  function computeFrenchVat(siren) {
    if (!/^\d{9}$/.test(siren)) return '';
    var num = parseInt(siren, 10);
    var key = (12 + 3 * (num % 97)) % 97;
    return 'FR' + (key < 10 ? '0' + key : String(key)) + siren;
  }

  function setFieldValue(selectorList, value) {
    if (!value) return;
    for (var i = 0; i < selectorList.length; i++) {
      var el = document.querySelector(selectorList[i]);
      if (el) {
        var proto = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value');
        if (proto && proto.set) {
          proto.set.call(el, value);
        } else {
          el.value = value;
        }
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
        return;
      }
    }
  }

  function findSiretInput() {
    return (
      document.getElementById('billing_comptafec_siret') ||
      document.querySelector('input[id*="comptafec"][id*="siret"]') ||
      document.querySelector('input[name*="comptafec"][name*="siret"]')
    );
  }

  function ensureStatusBox(siretInput) {
    var existing = document.getElementById('comptafec-checkout-helper');
    if (existing) return existing;

    var wrap = document.createElement('div');
    wrap.id = 'comptafec-checkout-helper';
    wrap.className = 'comptafec-checkout-helper';

    if (cfg.autofillEnabled && cfg.ajaxUrl && cfg.nonce) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'button comptafec-lookup-btn';
      btn.textContent = (cfg.i18n && cfg.i18n.lookupBtn) || 'Remplir via Annuaire officiel';
      btn.addEventListener('click', function () {
        runLookup(siretInput);
      });
      wrap.appendChild(btn);
    }

    var msg = document.createElement('span');
    msg.className = 'comptafec-status-msg';
    msg.setAttribute('aria-live', 'polite');
    wrap.appendChild(msg);

    var container = siretInput.closest('.form-row, .wc-block-components-text-input') || siretInput.parentNode;
    if (container && container.parentNode) {
      container.parentNode.insertBefore(wrap, container.nextSibling);
    }
    return wrap;
  }

  function setStatus(type, text) {
    var box = document.getElementById('comptafec-checkout-helper');
    if (!box) return;
    var msg = box.querySelector('.comptafec-status-msg');
    if (!msg) return;
    msg.className = 'comptafec-status-msg comptafec-status-' + type;
    msg.textContent = text;
  }

  function validateLocally(siretInput) {
    var digits = normalizeDigits(siretInput.value);
    if (!digits) {
      setStatus('idle', '');
      return false;
    }
    if (!isValidSirenOrSiret(digits)) {
      setStatus('error', (cfg.i18n && cfg.i18n.invalidSiret) || 'Numero SIREN/SIRET invalide (9 ou 14 chiffres).');
      return false;
    }
    var siren = digits.slice(0, 9);
    var vat = computeFrenchVat(siren);
    var vatInput =
      document.getElementById('billing_comptafec_tva_intra') ||
      document.querySelector('input[id*="comptafec"][id*="tva"]');
    if (vatInput && !vatInput.value.trim() && vat) {
      setFieldValue(['#' + vatInput.id], vat);
    }
    setStatus('ok', ((cfg.i18n && cfg.i18n.validPrefix) || 'Identifiant valide · TVA calculee : ') + vat);
    return true;
  }

  function runLookup(siretInput) {
    if (!validateLocally(siretInput)) return;
    var digits = normalizeDigits(siretInput.value);
    setStatus('loading', (cfg.i18n && cfg.i18n.loading) || 'Recherche Annuaire des Entreprises...');

    var body = new URLSearchParams();
    body.set('action', 'comptafec_lookup_siret');
    body.set('nonce', cfg.nonce || '');
    body.set('query', digits);

    fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    })
      .then(function (r) { return r.json(); })
      .then(function (payload) {
        if (!payload || !payload.success || !payload.data) {
          var errMsg = (payload && payload.data && payload.data.message) || (cfg.i18n && cfg.i18n.notFound) || 'Entreprise introuvable.';
          setStatus('error', errMsg);
          return;
        }
        var d = payload.data;
        setFieldValue(['#billing_company', 'input[id="billing-company"]', 'input[autocomplete="organization"]'], d.company_name || '');
        setFieldValue(['#billing_address_1', 'input[id="billing-address_1"]', 'input[autocomplete="address-line1"]'], d.address_1 || '');
        setFieldValue(['#billing_postcode', 'input[id="billing-postcode"]', 'input[autocomplete="postal-code"]'], d.postcode || '');
        setFieldValue(['#billing_city', 'input[id="billing-city"]', 'input[autocomplete="address-level2"]'], d.city || '');
        setFieldValue(['#billing_comptafec_tva_intra', 'input[id*="comptafec"][id*="tva"]'], d.vat_number || '');
        if (d.siret) {
          setFieldValue(['#billing_comptafec_siret', 'input[id*="comptafec"][id*="siret"]'], d.siret);
        }
        var label = d.company_name ? d.company_name + (d.city ? ' (' + d.city + ')' : '') : 'Societe trouvee';
        setStatus('ok', label);
      })
      .catch(function () {
        setStatus('error', (cfg.i18n && cfg.i18n.networkErr) || 'Service Annuaire temporairement indisponible.');
      });
  }

  function bindOnce() {
    var siretInput = findSiretInput();
    if (!siretInput || siretInput.dataset.comptafecBound === '1') return;
    siretInput.dataset.comptafecBound = '1';
    ensureStatusBox(siretInput);
    siretInput.addEventListener('blur', function () {
      validateLocally(siretInput);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindOnce);
  } else {
    bindOnce();
  }

  if (typeof MutationObserver !== 'undefined') {
    var obs = new MutationObserver(function () {
      bindOnce();
    });
    obs.observe(document.documentElement, { childList: true, subtree: true });
  }
})();
