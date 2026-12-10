(function () {
  const cfg = window.ppaccessGifts || {};
  // Strings go through wp.i18n (a script dependency).
  const { __, sprintf } = window.wp.i18n;
  const core = window.ppaccessCore || {};

  async function postJSON(path, payload) {
    return core.api.postJSONOrThrow(cfg, path, payload);
  }

  function formData(form) {
    const data = {};
    new FormData(form).forEach((value, key) => {
      data[key] = typeof value === 'string' ? value.trim() : value;
    });
    return data;
  }

  function setMessage(root, message, type) {
    const target = root.querySelector('[data-ppaccess-gift-message]');
    if (!target) return;
    target.hidden = !message;
    target.textContent = message || '';
    target.className = 'ppaccess-gift-message ' + (type ? 'is-' + type : '');
  }

  function setCouponMessage(root, message, type) {
    const target = root.querySelector('[data-ppaccess-gift-coupon-message]');
    if (!target) return;
    target.textContent = message || '';
    target.className = 'ppaccess-gift-coupon-message ' + (type ? 'is-' + type : '');
  }

  function renderGiftSuccess(root, result) {
    const target = root.querySelector('[data-ppaccess-gift-message]');
    if (!target) return;

    target.hidden = false;
    target.className = 'ppaccess-gift-message is-success';
    target.innerHTML = '';

    const intro = document.createElement('p');
    if (result && result.delivery_email_sent) {
      intro.textContent = __('Gift subscription purchased. The recipient email has been sent.', 'paywallproject');
    } else if (result && result.delivery_error) {
      intro.textContent = __('Gift subscription purchased, but the recipient email could not be sent automatically. Share the gift code or redemption link below.', 'paywallproject');
    } else {
      intro.textContent = __('Gift subscription purchased. The recipient email will be sent based on your delivery date.', 'paywallproject');
    }
    target.appendChild(intro);

    if (result && result.redeem_code) {
      const codeRow = document.createElement('p');
      codeRow.className = 'ppaccess-gift-success-detail';
      const label = document.createElement('span');
      label.textContent = __('Gift code', 'paywallproject');
      const code = document.createElement('code');
      code.textContent = result.redeem_code;
      codeRow.append(label, code);
      target.appendChild(codeRow);
    }

    if (result && result.redeem_link) {
      const linkRow = document.createElement('p');
      linkRow.className = 'ppaccess-gift-success-detail';
      const label = document.createElement('span');
      label.textContent = __('Redemption link', 'paywallproject');
      const link = document.createElement('a');
      link.href = result.redeem_link;
      link.textContent = result.redeem_link;
      linkRow.append(label, link);
      target.appendChild(linkRow);
    }

    if (result && result.delivery_error) {
      const error = document.createElement('p');
      error.className = 'ppaccess-gift-success-note';
      /* translators: %s: why the gift email was not sent */
      error.textContent = sprintf(__('Email status: %s', 'paywallproject'), result.delivery_error);
      target.appendChild(error);
    }
  }

  function selectedLevel(form) {
    const select = form.querySelector('[data-ppaccess-gift-level]');
    return select ? select.value : '';
  }

  function formatMoney(cents, currency) {
    return core.money.format(cfg.currency_format || {}, cents, currency);
  }

  function deliveryLabel(value) {
    if (!value) return __('Today', 'paywallproject');
    const date = new Date(value + 'T00:00:00');
    if (isNaN(date.getTime())) return __('Today', 'paywallproject');
    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function normalizeCouponCode(code) {
    return core.coupon.normalizeCode(code);
  }

  function initCheckout(root) {
    const form = root.querySelector('[data-ppaccess-gift-form]');
    if (!form) return;

    let stripe = null;
    let elements = null;
    let card = null;
    let giftId = 0;
    let paymentIntentId = '';
    let cardComplete = false;
    let couponTotalLabel = '';
    let couponAmountCents = null;
    let couponTimer = null;
    let couponRequestId = 0;
    let lastCheckedCouponCode = null;
    let couponAppliedCode = null;
    const submit = form.querySelector('[data-ppaccess-gift-submit]');
    const paymentTarget = form.querySelector('[data-ppaccess-gift-payment-element]');
    const errorTarget = form.querySelector('[data-ppaccess-gift-card-errors]');
    const levelSelect = form.querySelector('[data-ppaccess-gift-level]');
    const couponInput = form.querySelector('input[name="coupon"]');
    const deliveryInput = form.querySelector('input[name="delivery_at"]');
    const summaryPlan = root.querySelector('[data-ppaccess-gift-summary-plan]');
    const summaryDuration = root.querySelector('[data-ppaccess-gift-summary-duration]');
    const summaryDelivery = root.querySelector('[data-ppaccess-gift-summary-delivery]');
    const summaryTotal = root.querySelector('[data-ppaccess-gift-summary-total]');
    const summaryStage = root.querySelector('[data-ppaccess-gift-summary-stage]');

    function selectedLevelOption() {
      return levelSelect && levelSelect.selectedIndex >= 0 ? levelSelect.options[levelSelect.selectedIndex] : null;
    }

    function setStage(message) {
      if (summaryStage) summaryStage.textContent = message;
    }

    function updateSummary() {
      const option = selectedLevelOption();
      const hasLevel = option && option.value;
      if (summaryPlan) {
        summaryPlan.textContent = hasLevel ? (option.dataset.label || option.textContent || '').trim() : __('Select a gift', 'paywallproject');
      }
      if (summaryDuration) {
        summaryDuration.textContent = hasLevel ? (option.dataset.duration || __('Gift access', 'paywallproject')) : __('Pending', 'paywallproject');
      }
      if (summaryDelivery) {
        summaryDelivery.textContent = deliveryLabel(deliveryInput ? deliveryInput.value : '');
      }
      if (summaryTotal) {
        summaryTotal.textContent = hasLevel ? (couponTotalLabel || option.dataset.priceLabel || formatMoney(option.dataset.amount, option.dataset.currency)) : __('Select a gift', 'paywallproject');
      }
    }

    function selectedCurrency() {
      const option = selectedLevelOption();
      return option && option.value ? (option.dataset.currency || cfg.currency || 'usd') : (cfg.currency || 'usd');
    }

    function selectedBaseAmountCents() {
      const option = selectedLevelOption();
      if (!option || !option.value) return 0;
      const amount = parseInt(option.dataset.amount || '0', 10);
      return isNaN(amount) ? 0 : Math.max(0, amount);
    }

    function selectedAmountCents() {
      if (couponAmountCents !== null) return couponAmountCents;
      return selectedBaseAmountCents();
    }

    // Products ticked under "Add to the gift" are paid with the gift.
    function productsAmountCents() {
      let cents = 0;
      form.querySelectorAll('[data-ppaccess-extras] [data-ppaccess-extra]').forEach((row) => {
        const box = row.querySelector('input[type="checkbox"]');
        if (box && box.checked) cents += parseInt(row.getAttribute('data-amount') || '0', 10) || 0;
      });
      return cents;
    }

    function resetGiftState(preserveCouponTotal) {
      giftId = 0;
      paymentIntentId = '';
      if (!preserveCouponTotal) {
        couponTotalLabel = '';
        couponAmountCents = null;
        couponAppliedCode = null;
      }
      setStage(__('Ready when your gift details are complete.', 'paywallproject'));
      updateSummary();
    }

    function clearCouponState() {
      window.clearTimeout(couponTimer);
      couponRequestId++;
      lastCheckedCouponCode = null;
      couponAppliedCode = null;
      couponTotalLabel = '';
      couponAmountCents = null;
      setCouponMessage(root, '', '');
      resetGiftState(true);
    }

    function discardCouponDiscount() {
      lastCheckedCouponCode = null;
      couponAppliedCode = null;
      couponTotalLabel = '';
      couponAmountCents = null;
      resetGiftState(true);
    }

    async function validateCoupon() {
      if (!couponInput) return true;

      const code = (couponInput.value || '').trim();
      const normalizedCode = normalizeCouponCode(code);
      if (!normalizedCode) {
        clearCouponState();
        return true;
      }

      const level = selectedLevel(form);
      if (!level) {
        couponRequestId++;
        discardCouponDiscount();
        setCouponMessage(root, __('Select a gift before entering a coupon code.', 'paywallproject'), 'error');
        return false;
      }

      if (normalizedCode === lastCheckedCouponCode) {
        return couponAppliedCode === normalizedCode;
      }

      const thisRequest = ++couponRequestId;
      setCouponMessage(root, __('Checking coupon...', 'paywallproject'), 'pending');

      try {
        const result = await postJSON('/public/gifts/coupon', {
          level,
          coupon: code
        });
        if (thisRequest !== couponRequestId) return false;

        const appliedCode = result.coupon && result.coupon.code ? String(result.coupon.code) : normalizedCode;
        const appliedNormalizedCode = normalizeCouponCode(appliedCode);
        const amount = parseInt(result.amount_cents || 0, 10);

        couponInput.value = appliedCode;
        lastCheckedCouponCode = appliedNormalizedCode;
        couponAppliedCode = appliedNormalizedCode;
        couponAmountCents = isNaN(amount) ? null : Math.max(0, amount);
        couponTotalLabel = result.formatted || formatMoney(couponAmountCents, selectedCurrency());
        resetGiftState(true);

        const saved = Math.max(0, selectedBaseAmountCents() - selectedAmountCents());
        /* translators: 1: coupon code, 2: amount saved */
        setCouponMessage(root, sprintf(__('Coupon %1$s applied. You saved %2$s.', 'paywallproject'), appliedCode, formatMoney(saved, selectedCurrency())), 'success');
        return true;
      } catch (error) {
        if (thisRequest !== couponRequestId) return false;
        lastCheckedCouponCode = normalizedCode;
        couponAppliedCode = null;
        couponTotalLabel = '';
        couponAmountCents = null;
        resetGiftState(true);
        setCouponMessage(root, error.message, 'error');
        return false;
      }
    }

    function queueCouponValidation(delay) {
      if (!couponInput) return;
      window.clearTimeout(couponTimer);
      if (!(couponInput.value || '').trim()) {
        clearCouponState();
        return;
      }
      if (normalizeCouponCode(couponInput.value) !== lastCheckedCouponCode) {
        couponRequestId++;
        discardCouponDiscount();
        setCouponMessage(root, '', '');
      }
      couponTimer = window.setTimeout(validateCoupon, delay);
    }

    const isAuthorizeNet = cfg.payment_gateway === 'authorizenet';
    let anetCard = null;

    function initCardElement() {
      if (!paymentTarget) return;
      if (isAuthorizeNet) {
        if (!cfg.authorizenet_login_id || !cfg.authorizenet_client_key || !core.authorizeNetCard) {
          setMessage(root, __('Authorize.net is not configured.', 'paywallproject'), 'error');
          if (submit) submit.disabled = true;
          return;
        }
        anetCard = core.authorizeNetCard.create(cfg, paymentTarget, errorTarget);
        anetCard.on('change', (event) => {
          cardComplete = !!event.complete;
        });
        return;
      }
      if (!cfg.publishable_key || !window.Stripe) {
        setMessage(root, __('Stripe is not configured.', 'paywallproject'), 'error');
        if (submit) submit.disabled = true;
        return;
      }

      // A site charging through the PaywallProject platform makes payments on
      // its own connected account, and Stripe.js has to be told so — without it
      // Elements builds a payment for the platform's account, which holds none
      // of this publisher's customers.
      stripe = cfg.stripe_account
        ? window.Stripe(cfg.publishable_key, { stripeAccount: cfg.stripe_account })
        : window.Stripe(cfg.publishable_key);
      const cardSetup = core.stripeCard.create(stripe, paymentTarget, errorTarget);
      elements = cardSetup.elements;
      card = cardSetup.card;
      card.on('change', (event) => {
        cardComplete = !!event.complete;
      });
    }

    function completePurchase(result) {
      form.hidden = true;
      setStage(__('Gift purchased.', 'paywallproject'));
      renderGiftSuccess(root, result || {});
    }

    form.addEventListener('change', (event) => {
      if (event.target && event.target.name === 'level') {
        resetGiftState();
        lastCheckedCouponCode = null;
        if (couponInput && (couponInput.value || '').trim()) {
          queueCouponValidation(0);
        } else {
          setCouponMessage(root, '', '');
        }
      }
      if (event.target && event.target.name === 'delivery_at') {
        updateSummary();
      }
    });

    form.addEventListener('input', (event) => {
      if (event.target && event.target.name === 'delivery_at') {
        updateSummary();
      }
      if (event.target && event.target.name === 'coupon') {
        queueCouponValidation(450);
      }
    });

    if (couponInput) {
      couponInput.addEventListener('blur', () => {
        window.clearTimeout(couponTimer);
        validateCoupon();
      });
    }

    updateSummary();
    initCardElement();

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      setMessage(root, '', '');

      if (!form.checkValidity()) {
        form.reportValidity();
        return;
      }

      try {
        if (couponInput && (couponInput.value || '').trim()) {
          const couponValid = await validateCoupon();
          if (!couponValid) return;
        }

        const amountCents = selectedAmountCents() + productsAmountCents();
        const data = formData(form);
        if (window.ppaccessExtrasPicks) {
          data.extras = window.ppaccessExtrasPicks(form);
          data.extras_ship_to = window.ppaccessExtrasShipTo(form);
        }
        Object.keys(data).forEach((key) => {
          if (key.indexOf('ppaccess_extra') === 0 || key.indexOf('ppaccess_ship_') === 0) delete data[key];
        });

        if (amountCents > 0 && !cardComplete) {
          throw new Error(__('Please enter your card details.', 'paywallproject'));
        }
        if (!core.captcha.hasAnswer(cfg, form)) {
          throw new Error(__('Please tick the security check box first.', 'paywallproject'));
        }

        if (submit) submit.disabled = true;
        setStage(__('Processing payment.', 'paywallproject'));
        setMessage(root, __('Processing payment...', 'paywallproject'), '');

        if (amountCents > 0) {
          if (isAuthorizeNet) {
            if (!anetCard) {
              throw new Error(__('Authorize.net is not configured.', 'paywallproject'));
            }
            const paymentMethod = await anetCard.createPaymentMethod();
            if (paymentMethod.error || !paymentMethod.paymentMethod) {
              throw new Error((paymentMethod.error && paymentMethod.error.message) || __('Card was declined.', 'paywallproject'));
            }
            data.payment_method = paymentMethod.paymentMethod.id;
          } else {
            if (!stripe || !card) {
              throw new Error(__('Stripe is not configured.', 'paywallproject'));
            }

            const buyerName = ((data.purchaser_first_name || '') + ' ' + (data.purchaser_last_name || '')).trim();
            const billingDetails = {
              email: data.purchaser_email || ''
            };
            if (buyerName) billingDetails.name = buyerName;

            const paymentMethod = await stripe.createPaymentMethod({
              type: 'card',
              card,
              billing_details: billingDetails
            });

            if (paymentMethod.error) {
              throw new Error(paymentMethod.error.message || __('Card was declined.', 'paywallproject'));
            }

            data.payment_method = paymentMethod.paymentMethod.id;
          }
        }

        // The charge is CAPTCHA-protected; a reader the CAPTCHA turns away is
        // emailed a code instead (core/email-code.js).
        const body = await core.captcha.add(cfg, form, data, 'ppaccess_gift_checkout');
        const sent = await core.emailCode.post(cfg, form, '/public/gifts/checkout-intent', body, {
          ready: () => { if (submit) submit.disabled = false; },
          busy: () => { if (submit) submit.disabled = true; },
          say: (message, isError) => setMessage(root, message, isError ? 'error' : '')
        }, 'purchaser_email');
        core.captcha.reset(cfg, form);
        if (!sent.ok || !sent.body) {
          throw new Error((sent.body && sent.body.message) || __('Payment failed.', 'paywallproject'));
        }
        const intent = sent.body;
        giftId = intent.gift_id || 0;
        paymentIntentId = intent.payment_intent_id || '';

        if (intent.status === 'succeeded') {
          completePurchase(intent);
          return;
        }

        if (!intent.client_secret) {
          throw new Error(__('Payment did not complete.', 'paywallproject'));
        }

        const result = await stripe.confirmCardPayment(intent.client_secret);
        if (result.error) throw new Error(result.error.message || __('Payment failed.', 'paywallproject'));

        const pi = result.paymentIntent || {};
        if (pi.status !== 'succeeded') {
          /* translators: %s: Stripe payment status, such as processing */
          setMessage(root, sprintf(__('Payment status: %s.', 'paywallproject'), pi.status || 'pending'), 'info');
          return;
        }
        const finalized = await postJSON('/public/gifts/finalize-payment', {
          gift_id: giftId,
          payment_intent_id: pi.id || paymentIntentId,
          finalize_token: intent.finalize_token || ''
        });
        completePurchase(finalized);
      } catch (error) {
        setStage(__('Ready when your gift details are complete.', 'paywallproject'));
        setMessage(root, error.message, 'error');
      } finally {
        if (submit) submit.disabled = false;
      }
    });
  }

  function initRedemption(root) {
    const form = root.querySelector('[data-ppaccess-gift-redeem-form]');
    if (!form) return;
    const submit = form.querySelector('[data-ppaccess-gift-redeem-submit]');
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      setMessage(root, '', '');
      if (submit) submit.disabled = true;
      try {
        const result = await postJSON('/public/gifts/redeem', formData(form));
        setMessage(root, __('Gift activated. Redirecting...', 'paywallproject'), 'success');
        window.location.href = result.redirect_url || cfg.account_url || '/';
      } catch (error) {
        setMessage(root, error.message, 'error');
      } finally {
        if (submit) submit.disabled = false;
      }
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-ppaccess-gift-checkout]').forEach(initCheckout);
    document.querySelectorAll('[data-ppaccess-gift-redemption]').forEach(initRedemption);
  });
})();
