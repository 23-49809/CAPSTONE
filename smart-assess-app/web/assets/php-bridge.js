(function () {
  'use strict';

  var config = window.SMART_ASSESS_CONFIG || {};
  var selectedFiles = Object.create(null);
  var formValues = Object.create(null);
  var internalRowActions = Object.create(null);
  var isOwner = true;
  var ownerLookupSequence = 0;
  var ownerLookupReference = '';
  var ownerLookupForm = null;

  window.SMART_ASSESS_SET_FILE = function (key, file) {
    selectedFiles[key] = file;
  };
  window.SMART_ASSESS_REMOVE_FILE = function (key) {
    delete selectedFiles[key];
  };
  window.SMART_ASSESS_NOTICE = notice;

  function notice(message, tone) {
    var node = document.createElement('div');
    node.className = 'login-error';
    if (tone === 'sent') {
      node.style.color = 'var(--success)';
      node.style.background = 'var(--success-bg)';
    } else if (tone === 'pending') {
      node.style.color = 'var(--warn)';
      node.style.background = 'var(--warn-bg)';
    }
    node.setAttribute('role', 'alert');
    node.textContent = message;
    node.style.position = 'fixed';
    node.style.zIndex = '1000';
    node.style.top = '16px';
    node.style.left = '50%';
    node.style.transform = 'translateX(-50%)';
    node.style.maxWidth = 'min(560px, calc(100vw - 32px))';
    document.body.appendChild(node);
    window.setTimeout(function () { node.remove(); }, tone ? 12000 : 6000);
  }

  // SMS result shown after the page reloads (internalSuccess redirects).
  var SMS_FEEDBACK_KEY = 'smartAssessSmsFeedback';
  function showStoredSmsFeedback() {
    var stored = null;
    try {
      stored = JSON.parse(sessionStorage.getItem(SMS_FEEDBACK_KEY) || 'null');
      sessionStorage.removeItem(SMS_FEEDBACK_KEY);
    } catch (error) {
      stored = null;
    }
    if (stored && typeof stored.text === 'string' && stored.text) {
      notice(stored.text, ['sent', 'failed', 'pending'].indexOf(stored.tone) > -1 ? stored.tone : 'pending');
    }
  }

  function currentInternalView() {
    try {
      var state = JSON.parse(localStorage.getItem('smartAssessMAOSystemV1') || '{}');
      return typeof state.view === 'string' ? state.view : 'dashboard';
    } catch (error) {
      return 'dashboard';
    }
  }

  function jsonRequest(action, data) {
    data = data || {};
    data.action = action;
    data.csrf = config.csrf;
    data.returnView = currentInternalView();
    return fetch(config.api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(data)
    }).then(function (response) {
      return response.json().catch(function () {
        // A non-JSON reply means the server failed before answering properly.
        throw new Error('The server could not process this request (HTTP ' + response.status + '). Please try again; if it keeps happening, contact the system administrator.');
      }).then(function (body) {
        if (!response.ok || !body.ok) {
          var failure = new Error(body.error || 'The request could not be completed.');
          failure.code = body.code || '';
          throw failure;
        }
        return body;
      });
    }, function () {
      throw new Error('Could not reach the server. Check your connection and try again.');
    });
  }

  function getJson(action, params) {
    var query = new URLSearchParams(params || {});
    query.set('action', action);
    return fetch(config.api + '?' + query.toString(), {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (response) {
      return response.json().then(function (body) {
        if (!response.ok || !body.ok) throw new Error(body.error || 'The request could not be completed.');
        return body;
      });
    });
  }

  function inputValue(id) {
    var element = document.getElementById('f-' + id);
    return element ? element.value : '';
  }

  var submitting = false;
  // One random key per application, kept when a submission has to be tried again (a lost response,
  // Submit pressed again), so the server returns the reference it already saved instead of saving the
  // application twice. The page makes a new key for every application it starts or resumes; with an
  // older page that has none, this script keeps its own, renewed when the application type changes
  // and after a confirmed success.
  var submissionKey = '';
  var submissionKeyFlow = '';
  function newSubmissionKey() {
    var bytes = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(bytes);
    return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }
  function submitPublicRequest() {
    if (submitting) return;   // ignore double clicks while a submission is in flight
    var page = window.SMART_ASSESS_PAGE || {};
    // The page's own form state is complete even for fields restored from a
    // saved draft (they were never typed in this page load).
    var live = typeof window.SMART_ASSESS_FORM === 'function' ? window.SMART_ASSESS_FORM() : null;
    var form = (live && live.formData) || page.formData || {};
    if (live && typeof live.formData.isOwner === 'boolean') isOwner = live.formData.isOwner;
    var transferType = inputValue('transferType') || formValues.transferType || form.transferType || '';
    var flow = live && live.flow ? live.flow
      : ((transferType || document.querySelector('[data-upload="ctcTdOrTitle"]')) ? 'landtransfer' : 'docreq');
    if (!submissionKey || submissionKeyFlow !== flow) { submissionKey = newSubmissionKey(); submissionKeyFlow = flow; }
    var key = live && /^[a-f0-9]{32}$/.test(String(live.submissionKey || '')) ? String(live.submissionKey) : submissionKey;
    var identityDocuments = isOwner
      ? [{ doc_key: 'ownerId', label: 'Property Owner National ID' }]
      : [
          { doc_key: 'requesterId', label: 'Authorized Representative National ID' },
          { doc_key: 'ownerId', label: 'Property Owner National ID' },
          { doc_key: 'authLetter', label: 'Authorization Letter' }
        ];
    var documents = flow === 'landtransfer'
      ? [
          { doc_key: 'ctcTdOrTitle', label: 'Certified True Copy of Tax Declaration or Title' },
          { doc_key: 'notarialDeed', label: 'Notarial Deed of Sale or Donation' },
          { doc_key: 'vicinityMap', label: 'Vicinity Map' },
          { doc_key: 'certNoImprovement', label: 'Certification of No Improvement' },
          { doc_key: 'taxClearance', label: 'Tax Clearance' }
        ].concat(identityDocuments)
      : identityDocuments;
    var contact = formValues.contact || inputValue('contact') || form.contact || '';
    var arpNumber = formValues.arp || inputValue('arp') || form.arp || '';
    var arpDigits = String(arpNumber).replace(/\D/g, '');
    if (arpDigits.length === 11 && arpDigits.indexOf('14') === 0) arpDigits = arpDigits.slice(2);
    arpDigits = arpDigits.slice(0, 9);
    if (arpDigits.length === 9) {
      arpNumber = '14-' + arpDigits.slice(0, 4) + '-' + arpDigits.slice(4);
    }
    var email = formValues.email || inputValue('email') || form.email || '';
    email = String(email).trim();
    if (email && email.indexOf('@') === -1) email += '@gmail.com';
    var payload = {
      flow: flow,
      first_name: formValues.firstName || inputValue('firstName') || form.firstName || '',
      middle_name: formValues.middleName || inputValue('middleName') || form.middleName || '',
      last_name: formValues.lastName || inputValue('lastName') || form.lastName || '',
      contact_number: contact,
      email: email,
      address_line: formValues.addressLine || inputValue('addressLine') || form.addressLine || '',
      province: formValues.province || inputValue('province') || form.province || 'Batangas',
      city: formValues.city || inputValue('city') || form.city || 'Mabini',
      zip_code: formValues.zip || inputValue('zip') || form.zip || '4202',
      document_type: formValues.documentType || inputValue('documentType') || form.documentType || '',
      transfer_type: transferType,
      purpose: formValues.purpose || inputValue('purpose') || form.purpose || '',
      arp_number: arpNumber,
      property_address: formValues.propertyAddress || inputValue('propertyAddress') || form.propertyAddress || '',
      // Property's barangay (Step 2). The requester's own barangay (Step 1) is separate.
      barangay: formValues.barangay || inputValue('barangay') || form.barangay || '',
      requester_barangay: formValues.requesterBarangay || inputValue('requesterBarangay') || form.requesterBarangay || '',
      documents: documents,
      draft_token: live && live.draftCode ? live.draftCode : undefined,
      terms_token: form.termsToken || undefined,
      submission_key: key,
      is_owner: document.getElementById('f-isOwner') ?
        document.getElementById('f-isOwner').checked : isOwner
    };
    // Only the National ID is accepted (front and back); no ID type is chosen or sent.
    // Document Requests: every chosen document (type and purpose). Each becomes its own request on
    // the server, all under one tracking number; one document is submitted as before.
    if (flow === 'docreq' && Array.isArray(form.documentRequests) && form.documentRequests.length) {
      payload.document_requests = form.documentRequests.map(function (item) {
        return { document_type: String(item.documentType || ''), purpose: String(item.purpose || '') };
      });
      payload.document_type = payload.document_requests[0].document_type;
      payload.purpose = payload.document_requests[0].purpose;
    }
    var body = new FormData();
    body.append('payload', JSON.stringify(payload));
    body.append('csrf', config.csrf);
    Object.keys(selectedFiles).forEach(function (key) {
      body.append('file_' + key, selectedFiles[key]);
    });
    submitting = true;
    return fetch(config.api + '?action=submit_request', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' },
      body: body
    }).then(function (response) {
      return response.json().then(function (result) {
        if (!response.ok || !result.ok) {
          // The saved Terms acceptance is outdated or no longer valid: the page
          // shows the Terms popup again, records a fresh acceptance, and only
          // then calls back to submit again. Nothing was saved by this attempt.
          if ((result.code === 'terms_outdated' || result.code === 'terms_required') &&
              typeof window.SMART_ASSESS_TERMS_RECOVER === 'function') {
            submitting = false;
            window.SMART_ASSESS_TERMS_RECOVER(result.code, submitPublicRequest);
            return;
          }
          var failure = new Error(result.error || 'The request could not be submitted.');
          failure.code = result.code || '';
          throw failure;
        }
        submissionKey = '';
        if (typeof window.SMART_ASSESS_DRAFT_DONE === 'function') window.SMART_ASSESS_DRAFT_DONE();
        window.location.assign('/index.php?submitted=' + encodeURIComponent(result.request.reference_no));
      });
    }).catch(function (error) {
      submitting = false;
      // Close the "Are you sure?" popup so the message is not hidden behind it.
      var cancel = document.querySelector('[data-action="cancel-submit"]');
      if (cancel) cancel.click();
      // A network failure leaves the draft intact, so nothing is lost.
      notice(error && /Failed to fetch|NetworkError|Load failed/i.test(String(error.message))
        ? 'Could not reach the server. Your application is still saved; check your connection and press Submit again.'
        : error.message, error && error.code === 'maintenance' ? 'pending' : undefined);
    });
  }

  // nextView: the page to open after the change (default: the page Staff are on).
  function internalSuccess(action, data, onError, nextView) {
    return jsonRequest(action, data).then(function (result) {
      var outcome = result && result.data;
      if (action === 'send_notification' && outcome && outcome.feedback) {
        try {
          sessionStorage.setItem(SMS_FEEDBACK_KEY, JSON.stringify({ tone: outcome.delivery_status, text: outcome.feedback }));
        } catch (error) {
          window.alert(outcome.feedback);
        }
      }
      var view = nextView || currentInternalView();
      if (nextView) {
        try {
          var saved = JSON.parse(localStorage.getItem('smartAssessMAOSystemV1') || '{}');
          saved.view = nextView;
          localStorage.setItem('smartAssessMAOSystemV1', JSON.stringify(saved));
        } catch (error) { /* the page still opens from its URL */ }
      }
      window.location.assign('/internal.php?view=' + encodeURIComponent(view));
    }).catch(function (error) {
      if (!onError || !onError(error)) notice(error.message);
    });
  }

  // An earlier SMS may already have reached this client. Sending anyway takes a
  // deliberate, audited step: reason, typed reference, password, risk accepted.
  function showSmsOverride(form, data, message) {
    var existing = document.getElementById('sms-override');
    if (existing) existing.remove();
    var panel = document.createElement('section');
    panel.id = 'sms-override';
    panel.className = 'nf-override';
    panel.setAttribute('role', 'alert');
    var field = function (label, control) {
      var wrap = document.createElement('div');
      wrap.className = 'field';
      var title = document.createElement('label');
      title.textContent = label;
      title.appendChild(control);
      control.style.display = 'block';
      control.style.width = '100%';
      control.style.marginTop = '4px';
      wrap.appendChild(title);
      return wrap;
    };
    var heading = document.createElement('h4');
    heading.textContent = 'SMS blocked: possible duplicate';
    var text = document.createElement('p');
    text.textContent = message;
    var warning = document.createElement('p');
    warning.textContent = 'Overriding can send this client a second SMS and spend another credit. Checking the IPROG account does not prove a resend is safe. Your name and reason are recorded.';
    var reason = document.createElement('textarea');
    reason.rows = 2;
    reason.maxLength = 500;
    var reference = document.createElement('input');
    reference.type = 'text';
    reference.autocomplete = 'off';
    var password = document.createElement('input');
    password.type = 'password';
    password.autocomplete = 'current-password';
    var ackLabel = document.createElement('label');
    ackLabel.className = 'nf-channel';
    var ack = document.createElement('input');
    ack.type = 'checkbox';
    ackLabel.appendChild(ack);
    ackLabel.appendChild(document.createTextNode(' I accept that the client may receive a duplicate SMS.'));
    var actions = document.createElement('div');
    actions.className = 'nf-actions';
    var cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'btn btn-outline';
    cancel.textContent = 'Cancel';
    var confirm = document.createElement('button');
    confirm.type = 'button';
    confirm.className = 'btn btn-primary';
    confirm.textContent = 'Send anyway';
    actions.appendChild(cancel);
    actions.appendChild(confirm);
    [heading, text, warning, field('Reason for overriding', reason), field('Type the reference number (' + data.requestRef + ')', reference),
      field('Your password', password), ackLabel, actions].forEach(function (node) { panel.appendChild(node); });
    form.parentNode.insertBefore(panel, form.nextSibling);
    cancel.addEventListener('click', function () { panel.remove(); });
    confirm.addEventListener('click', function () {
      confirm.disabled = true;
      confirm.textContent = 'Sending…';
      internalSuccess('send_notification', Object.assign({}, data, {
        override_unconfirmed: true,
        override_reason: reason.value,
        override_reference: reference.value,
        override_password: password.value,
        override_acknowledged: ack.checked
      }), undefined, 'dashboard').finally(function () {
        password.value = '';
        confirm.disabled = false;
        confirm.textContent = 'Send anyway';
      });
    });
    panel.scrollIntoView({ block: 'center' });
    reason.focus();
  }

  // Philippine mobile numbers are shown in local form (+639XXXXXXXXX -> 09XXXXXXXXX).
  // Display only: the stored number and the SMS format are unchanged.
  function localMobile(value) {
    var raw = String(value == null ? '' : value).trim();
    var match = /^\+?63(9\d{9})$/.exec(raw.replace(/[\s()-]/g, ''));
    return match ? '0' + match[1] : raw;
  }
  // Recipient phone/email shown on the notification form; the email box can
  // only be ticked when the request has an email address.
  function setNotificationContact(form, phone, email, placeholder) {
    var phoneDisplay = form.querySelector('#notification-phone');
    var emailDisplay = form.querySelector('#notification-email');
    var emailBox = form.querySelector('input[name="send_email"]');
    var smsBox = form.querySelector('input[name="send_sms"]');
    if (phoneDisplay) {
      phoneDisplay.textContent = (phone && localMobile(phone)) || placeholder || 'No phone number on file';
      phoneDisplay.classList.toggle('is-empty', !phone);
    }
    if (emailDisplay) {
      emailDisplay.textContent = email || placeholder || 'No email address on file';
      emailDisplay.classList.toggle('is-empty', !email);
    }
    if (emailBox) {
      var emailUsable = !!email && !(channelStatus && !channelStatus.email.ready);
      emailBox.disabled = !emailUsable;
      emailBox.checked = emailUsable;
    }
    if (smsBox) {
      var smsUsable = !!phone && !(channelStatus && !channelStatus.sms.ready);
      smsBox.disabled = !smsUsable;
      smsBox.checked = smsUsable;
    }
    applyChannelStatus(form);
  }

  // Live SMS/email service status on the Notifications page: a channel that
  // cannot work is unticked and locked, so it never blocks the other one.
  var channelStatus = null;
  var channelStatusLoading = false;
  // The technical service details (provider replies, credits, authorisation) are no longer
  // shown on the Staff form; an unavailable channel is still unticked and locked, with a plain
  // explanation on its label.
  function applyChannelStatus(form) {
    if (!channelStatus) return;
    [['sms', 'send_sms', 'SMS'], ['email', 'send_email', 'Email']].forEach(function (pair) {
      var status = channelStatus[pair[0]];
      var box = form.querySelector('input[name="' + pair[1] + '"]');
      if (box && !status.ready) {
        box.checked = false;
        box.disabled = true;
        var label = box.closest('label');
        if (label) label.title = pair[2] + ' is unavailable right now.';
      }
    });
  }
  // A request opened from its details or a rejection draft arrives already
  // selected, so ask the server for its recipient as if staff had chosen it.
  function loadPreselectedRecipient(form) {
    var select = form.querySelector('select[name="requestRef"]');
    if (!select || !select.value || (ownerLookupForm === form && ownerLookupReference === select.value)) return;
    if (form.getAttribute('data-recipient-ref') === select.value || form.getAttribute('data-recipient-failed') === select.value) return;
    updateNotificationOwner(select);
  }
  function loadChannelStatus() {
    var form = document.querySelector('form[data-form="send-notif"]');
    if (!form) return;
    loadPreselectedRecipient(form);
    if (channelStatus) {
      applyChannelStatus(form);
      return;
    }
    if (channelStatusLoading) return;
    channelStatusLoading = true;
    jsonRequest('notification_status', {}).then(function (result) {
      channelStatus = result.data;
      var current = document.querySelector('form[data-form="send-notif"]');
      if (current) applyChannelStatus(current);
    }).catch(function () {
      // Status unknown: both channels stay available and sending reports any failure.
      channelStatusLoading = false;
    });
  }

  function updateNotificationOwner(select) {
    var form = select.closest('form[data-form="send-notif"]');
    var nameDisplay = form && form.querySelector('#notification-owner-name');
    var reference = select.value;
    var sequence = ++ownerLookupSequence;
    if (!nameDisplay) return;
    form.removeAttribute('data-recipient-ref');
    form.removeAttribute('data-recipient-failed');
    ownerLookupReference = reference;
    ownerLookupForm = form;
    if (!reference) {
      nameDisplay.textContent = 'Select a reference number';
      nameDisplay.removeAttribute('title');
      setNotificationContact(form, '', '', 'Select a reference number');
      return;
    }
    nameDisplay.textContent = 'Loading…';
    nameDisplay.removeAttribute('title');
    setNotificationContact(form, '', '', 'Loading…');
    jsonRequest('lookup_request_owner', { reference: reference }).then(function (result) {
      if (sequence !== ownerLookupSequence || select.value !== reference) return;
      ownerLookupReference = '';
      form.setAttribute('data-recipient-ref', reference);
      var ownerName = result.data.ownerName || 'Owner name unavailable';
      var ownerType = result.data.ownerType;
      // The client's full name exactly as submitted on this request, with no extra labels.
      var shownName = result.data.submittedName || ownerName;
      nameDisplay.textContent = shownName;
      nameDisplay.classList.toggle('is-empty', shownName === 'Owner name unavailable');
      nameDisplay.title = shownName;
      setNotificationContact(form, result.data.contactNumber || '', result.data.email || '');
    }).catch(function () {
      if (sequence !== ownerLookupSequence || select.value !== reference) return;
      ownerLookupReference = '';
      form.setAttribute('data-recipient-failed', reference);
      nameDisplay.textContent = 'Owner name unavailable';
      nameDisplay.removeAttribute('title');
      setNotificationContact(form, '', '', 'Unavailable');
      notice('Could not load this request\'s contact details, so nothing can be sent yet. Select the reference number again to retry.');
    });
  }

  document.addEventListener('change', function (event) {
    var input = event.target;
    if (config.portal === 'internal' && input && input.matches('form[data-form="send-notif"] select[name="requestRef"]')) {
      updateNotificationOwner(input);
    }
    if (input && input.matches('[data-file-input]') && input.files && input.files[0]) {
      selectedFiles[input.getAttribute('data-file-input')] = input.files[0];
    }
    if (input && input.matches('[data-bind-select]')) {
      formValues[input.getAttribute('data-bind-select')] = input.value;
    }
    if (input && input.matches('#f-isOwner')) isOwner = input.checked;
  }, true);

  document.addEventListener('input', function (event) {
    var input = event.target;
    if (!input || !input.matches('[data-bind]')) return;
    var key = input.getAttribute('data-bind');
    formValues[key] = input.value;
    if (key === 'contact') formValues[key] = '+63' + input.value.replace(/\D/g, '').slice(0, 10);
    if (key === 'arp' && input.value && input.value.indexOf('14-') !== 0) formValues[key] = '14-' + input.value;
  }, true);

  document.addEventListener('click', function (event) {
    if (config.portal === 'client') {
      var clientAction = event.target.closest('[data-action]');
      if (!clientAction) return;
      var action = clientAction.getAttribute('data-action');
      if (action === 'confirm-submit') {
        event.preventDefault();
        event.stopImmediatePropagation();
        submitPublicRequest();
      } else if (action === 'track-search') {
        event.preventDefault();
        event.stopImmediatePropagation();
        var input = document.getElementById('track-input');
        var reference = input ? input.value.trim().toUpperCase() : '';
        // The page validates the format, shows inline errors and the
        // "Tracking…" state; older pages fall back to the plain check.
        if (window.SMART_ASSESS_TRACK && typeof window.SMART_ASSESS_TRACK.prepare === 'function') {
          if (!window.SMART_ASSESS_TRACK.prepare()) return;
        } else if (!reference) {
          notice('Enter a request reference number to track.');
          return;
        }
        window.location.assign('/index.php?track=' + encodeURIComponent(reference));
      }
      return;
    }

    var internalAction = event.target.closest('[data-action]');
    if (!internalAction) return;
    var actionName = internalAction.getAttribute('data-action');
    if (actionName === 'toggle-notification-client') {
      event.preventDefault();
      event.stopImmediatePropagation();
      var clientName = internalAction.nextElementSibling;
      if (!clientName || !clientName.classList.contains('notification-client-name')) return;
      clientName.hidden = !clientName.hidden;
      internalAction.setAttribute('aria-expanded', String(!clientName.hidden));
    } else if (actionName === 'view-archived-staff') {
      event.preventDefault();
      event.stopImmediatePropagation();
      openArchivedAccountDetails(internalAction.getAttribute('data-id'));
    } else if (actionName === 'logout') {
      event.preventDefault();
      event.stopImmediatePropagation();
      internalSuccess('internal_logout', {});
    } else if (actionName === 'start-processing' || actionName === 'complete-processing') {
      event.preventDefault();
      event.stopImmediatePropagation();
      var processId = internalAction.getAttribute('data-id');
      if (actionName === 'start-processing') {
        // Process Request: status Processing, then this request's Document Review.
        try {
          sessionStorage.setItem('saDocCheckRef', JSON.stringify({ kind: /^LT-/.test(processId) ? 'land' : 'doc', id: processId }));
        } catch (error) { /* storage blocked: the Document Review list opens instead */ }
      }
      internalSuccess(actionName === 'start-processing' ? 'start_processing' : 'complete_processing', {
        id: processId
      }, undefined, actionName === 'start-processing' ? 'document-check' : undefined);
    } else if (actionName === 'dc-decide') {
      // Document Review decision (Staff): record the review when the check finished, set the status
      // (Rejected or Out for Release), then open Send Updates with the matching draft.
      event.preventDefault();
      event.stopImmediatePropagation();
      var decideRef = internalAction.getAttribute('data-ref');
      var decideStatus = internalAction.getAttribute('data-status');
      var review = internalAction.getAttribute('data-review') === 'needed'
        ? jsonRequest('ai_verification_reviewed', { reference: decideRef }) : Promise.resolve();
      internalAction.disabled = true;
      review.then(function () {
        return jsonRequest('update_request_status', { id: decideRef, kind: internalAction.getAttribute('data-kind') || '', status: decideStatus });
      }).then(function (result) {
        if (!result.data || result.data.status !== decideStatus) throw new Error('The request status was not updated. Please try again.');
        try {
          sessionStorage.setItem('smartAssessNotifDraft', JSON.stringify({ ref: decideRef, kind: decideStatus === 'Rejected' ? 'rejected' : 'release' }));
          var savedState = JSON.parse(localStorage.getItem('smartAssessMAOSystemV1') || '{}');
          savedState.view = 'notifications';
          localStorage.setItem('smartAssessMAOSystemV1', JSON.stringify(savedState));
        } catch (error) { /* the Notifications view still opens from its URL */ }
        window.location.assign('/internal.php?view=notifications');
      }).catch(function (error) {
        internalAction.disabled = false;
        notice(error.message);
      });
    } else if (actionName === 'ai-requeue' || actionName === 'ai-mark-reviewed') {
      // AI document check (Staff only; the server checks the role).
      event.preventDefault();
      event.stopImmediatePropagation();
      // The page reloads after the change: reopen this request's review instead of the list.
      try {
        if (internalAction.getAttribute('data-kind')) {
          sessionStorage.setItem('saDocCheckRef', JSON.stringify({ kind: internalAction.getAttribute('data-kind'), id: internalAction.getAttribute('data-ref') }));
        }
      } catch (error) { /* storage blocked: the list opens instead */ }
      internalSuccess(actionName === 'ai-requeue' ? 'ai_verification_requeue' : 'ai_verification_reviewed', {
        reference: internalAction.getAttribute('data-ref')
      });
    } else if (actionName === 'ann-publish-now' || actionName === 'ann-unpublish' || actionName === 'ann-cancel') {
      event.preventDefault();
      event.stopImmediatePropagation();
      internalSuccess('announcement_transition', {
        id: internalAction.getAttribute('data-id'),
        transition: actionName
      });
    } else if (actionName === 'confirm-yes') {
      var state;
      try {
        state = JSON.parse(localStorage.getItem('smartAssessMAOSystemV1') || '{}');
      } catch (error) {
        notice('Could not read the selected action. Refresh the page and try again.');
        return;
      }
      var confirmation = state.confirm || {};
      var actionMap = {
        'archive-staff': 'archive_account',
        'restore-staff': 'restore_account',
        'delete-archived-staff': 'delete_account',
        'toggle-staff-status': 'toggle_account',
        'delete-ann': 'delete_announcement'
      };
      if (actionMap[confirmation.action]) {
        event.preventDefault();
        event.stopImmediatePropagation();
        internalSuccess(actionMap[confirmation.action], { id: confirmation.id });
      }
    }
  }, true);

  function rowActionDetails(actionCell) {
    var actions = Array.prototype.slice.call(actionCell.querySelectorAll('[data-action]')).map(function (control) {
      return {
        action: control.getAttribute('data-action'),
        id: control.getAttribute('data-id') || '',
        // Icon-only controls (e.g. Archive) have no text; use their accessible name.
        label: (control.textContent || '').trim() || control.getAttribute('aria-label') || control.getAttribute('title') || ''
      };
    });
    var names = actions.map(function (item) { return item.action; });
    var detailAction = null;
    if (names.indexOf('view-doc-req') !== -1) detailAction = 'view-doc-req';
    else if (names.indexOf('view-land-req') !== -1) detailAction = 'view-land-req';
    else if (names.indexOf('view-staff') !== -1) detailAction = 'view-staff';
    else if (names.indexOf('restore-staff') !== -1 || names.indexOf('delete-archived-staff') !== -1) detailAction = 'view-archived-staff';
    else if (names.indexOf('view-report') !== -1) detailAction = 'view-report';
    else if (names.indexOf('view-req-result') !== -1) detailAction = 'view-req-result';
    else if (names.indexOf('edit-ann') !== -1) detailAction = 'edit-ann';
    if (!detailAction) return null;

    var detail = actions.find(function (item) { return item.action === detailAction; });
    if (detailAction === 'view-archived-staff') {
      detail = actions.find(function (item) { return item.action === 'restore-staff' || item.action === 'delete-archived-staff'; });
    }
    if (!detail) return null;
    return { action: detailAction, id: detail.id, controls: actions };
  }

  function openArchivedAccountDetails(id) {
    var row = Array.prototype.slice.call(document.querySelectorAll('.table-wrap tr.record-clickable-row[data-action="view-archived-staff"]')).find(function (candidate) {
      return candidate.getAttribute('data-id') === id;
    });
    if (!row || !internalApp) return;
    var existing = internalApp.querySelector('[data-archived-account-detail]');
    if (existing) existing.remove();

    var details = internalRowActions['view-archived-staff:' + id];
    var overlay = document.createElement('div');
    overlay.className = 'modal-overlay';
    overlay.setAttribute('data-action', 'close-modal');
    overlay.setAttribute('data-archived-account-detail', '');
    var modal = document.createElement('div');
    modal.className = 'modal fade-in';
    var head = document.createElement('div');
    head.className = 'modal-head';
    var heading = document.createElement('h3');
    heading.textContent = row.querySelector('[data-label="Full Name"]')?.textContent.trim() || row.cells[0]?.textContent.trim() || 'Archived Account';
    head.appendChild(heading);
    var close = document.createElement('button');
    close.className = 'modal-close';
    close.type = 'button';
    close.setAttribute('data-action', 'close-modal');
    close.setAttribute('aria-label', 'Close');
    close.textContent = '×';
    head.appendChild(close);
    modal.appendChild(head);

    var card = document.createElement('div');
    card.className = 'review-card';
    Array.prototype.slice.call(row.cells).forEach(function (cell) {
      if (cell.classList.contains('actions-cell')) return;
      var item = document.createElement('div');
      item.className = 'review-row';
      var label = document.createElement('span');
      label.className = 'k';
      label.textContent = cell.getAttribute('data-label') || '';
      var value = document.createElement('span');
      value.className = 'v';
      value.textContent = cell.textContent.trim();
      item.appendChild(label);
      item.appendChild(value);
      card.appendChild(item);
    });
    modal.appendChild(card);

    var footer = document.createElement('div');
    footer.className = 'modal-foot';
    (details || []).forEach(function (control) {
      if (control.action !== 'restore-staff' && control.action !== 'delete-archived-staff') return;
      var button = document.createElement('button');
      button.type = 'button';
      button.className = control.action === 'delete-archived-staff' ? 'btn btn-outline danger' : 'btn btn-primary';
      button.setAttribute('data-action', control.action);
      button.setAttribute('data-id', id);
      button.textContent = control.label;
      footer.appendChild(button);
    });
    modal.appendChild(footer);
    overlay.appendChild(modal);
    internalApp.appendChild(overlay);
  }

  function enhanceInternalDetails(root) {
    root.querySelectorAll('.modal').forEach(function (modal) {
      if (modal.dataset.rowActionsEnhanced === 'true') return;
      var staffHeading = modal.querySelector('.modal-head p');
      var editStaff = modal.querySelector('.modal-foot [data-action="edit-staff"]');
      if (staffHeading && staffHeading.textContent.trim() === 'Staff Information' && editStaff) {
        var staffId = editStaff.getAttribute('data-id');
        var staffActions = internalRowActions['view-staff:' + staffId] || [];
        var footer = modal.querySelector('.modal-foot');
        staffActions.forEach(function (control) {
          if (control.action !== 'toggle-staff-status' && control.action !== 'archive-staff') return;
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-outline';
          button.setAttribute('data-action', control.action);
          button.setAttribute('data-id', staffId);
          button.textContent = control.label;
          footer.insertBefore(button, editStaff);
        });
        modal.dataset.rowActionsEnhanced = 'true';
        return;
      }

      var announcementForm = modal.querySelector('form[data-form="save-ann"]');
      if (announcementForm) {
        var announcementId = announcementForm.getAttribute('data-id');
        var announcementActions = internalRowActions['edit-ann:' + announcementId] || [];
        var announcementFooter = announcementForm.querySelector('.modal-foot');
        announcementActions.forEach(function (control) {
          if (control.action === 'edit-ann') return;
          var button = document.createElement('button');
          button.type = 'button';
          button.className = control.action === 'delete-ann' ? 'btn btn-outline danger' : 'btn btn-outline';
          button.setAttribute('data-action', control.action);
          button.setAttribute('data-id', announcementId);
          button.textContent = control.label;
          announcementFooter.insertBefore(button, announcementFooter.firstChild);
        });
        modal.dataset.rowActionsEnhanced = 'true';
      }
    });
  }

  function enhanceSentNotifications(root) {
    if (config.portal !== 'internal') return;

    var panel = Array.prototype.slice.call(root.querySelectorAll('.panel-card')).find(function (candidate) {
      var heading = candidate.querySelector(':scope > h3');
      return heading && heading.textContent.trim().endsWith('Sent Notifications');
    });
    if (!panel || panel.querySelector(':scope > .sent-notifications-accordion')) return;

    var heading = panel.querySelector(':scope > h3');
    var notificationItems = Array.prototype.slice.call(panel.querySelectorAll(':scope > .notif-item'));
    var emptyState = panel.querySelector(':scope > .empty-state');
    var orderedNotifications = ((window.SMART_ASSESS_PAGE || {}).notifs || []).slice().sort(function (a, b) {
      return String(b.sentAt || '').localeCompare(String(a.sentAt || ''));
    });

    var details = document.createElement('details');
    details.className = 'sent-notifications-accordion';
    var summary = document.createElement('summary');
    summary.className = 'sent-notifications-summary';
    summary.appendChild(heading);
    details.appendChild(summary);

    var list = document.createElement('div');
    list.className = 'sent-notifications-list';
    if (notificationItems.length) {
      notificationItems.forEach(function (item, index) {
        var notification = orderedNotifications[index] || {};
        var title = item.querySelector('.ni-top b');
        if (title) title.remove();

        var referenceLine = item.querySelector('.ni-when');
        if (referenceLine) {
          var reference = String(notification.requestRef || '');
          var referenceButton = document.createElement('button');
          referenceButton.type = 'button';
          referenceButton.className = 'notification-reference';
          referenceButton.textContent = reference || 'Reference unavailable';
          referenceButton.disabled = !reference;
          referenceButton.setAttribute('data-action', 'toggle-notification-client');
          referenceButton.setAttribute('aria-expanded', 'false');

          var clientName = document.createElement('span');
          clientName.className = 'notification-client-name';
          clientName.hidden = Boolean(reference);
          clientName.textContent = notification.clientName || 'Client information unavailable';

          var tail = reference && referenceLine.textContent.indexOf(reference) === 0
            ? referenceLine.textContent.slice(reference.length)
            : '';
          referenceLine.replaceChildren(referenceButton, clientName, document.createTextNode(tail));
        }
        item.dataset.notificationEnhanced = 'true';
        list.appendChild(item);
      });
    } else if (emptyState) {
      list.appendChild(emptyState);
    }
    details.appendChild(list);
    panel.appendChild(details);
  }

  function enhanceInternalTables(root) {
    if (config.portal !== 'internal') return;

    root.querySelectorAll('.table-wrap table').forEach(function (table) {
      if (table.dataset.actionsColumnRemoved === 'true') return;
      var headerRow = table.querySelector('thead tr');
      if (!headerRow) return;
      var headers = Array.prototype.slice.call(headerRow.children);
      var actionsIndex = headers.findIndex(function (header) {
        return header.classList.contains('actions-cell') || header.textContent.trim().toLowerCase() === 'actions';
      });
      if (actionsIndex === -1) return;

      var header = headers[actionsIndex];
      var labels = headers.map(function (cell) { return cell.textContent.trim(); });
      Array.prototype.slice.call(table.querySelectorAll('tbody tr')).forEach(function (row) {
        var cells = Array.prototype.slice.call(row.children);
        var actionCell = cells[actionsIndex];
        var emptyCell = row.querySelector('td[colspan]');
        if (emptyCell && cells.length === 1) {
          var oldSpan = Number(emptyCell.getAttribute('colspan'));
          if (oldSpan > 1) emptyCell.setAttribute('colspan', String(oldSpan - 1));
        }
        if (actionCell && actionCell.tagName === 'TD' && !actionCell.hasAttribute('colspan')) {
          var detail = rowActionDetails(actionCell);
          if (detail) {
            var actionKey = detail.action + ':' + detail.id;
            internalRowActions[actionKey] = detail.controls;
            row.classList.add('record-clickable-row');
            if (detail.action === 'view-doc-req' || detail.action === 'view-land-req') row.classList.add('request-clickable-row');
            row.setAttribute('data-action', detail.action);
            row.setAttribute('data-id', detail.id);
            row.setAttribute('tabindex', '0');
            row.setAttribute('aria-label', 'Open ' + (labels[0] || 'record') + ' details for ' + detail.id);
            row.setAttribute('aria-keyshortcuts', 'Enter Space');
            row.dataset.rowActionsEnhanced = 'true';
            row.addEventListener('keydown', function (event) {
              if (event.target !== row || (event.key !== 'Enter' && event.key !== ' ')) return;
              event.preventDefault();
              row.click();
            });
          }
          actionCell.remove();
        } else if (actionCell && actionCell.tagName === 'TD' && actionCell.hasAttribute('colspan')) {
          var oldSpan = Number(actionCell.getAttribute('colspan'));
          if (oldSpan > 1) actionCell.setAttribute('colspan', String(oldSpan - 1));
        }
      });

      header.remove();
      var colgroup = table.querySelector('colgroup');
      if (colgroup && colgroup.children[actionsIndex]) colgroup.children[actionsIndex].remove();
      table.classList.remove('has-actions');
      table.dataset.actionsColumnRemoved = 'true';
    });
    enhanceInternalDetails(root);
    enhanceSentNotifications(root);
  }

  function enhanceProfileAvatar(root) {
    if (config.portal !== 'internal') return;
    var avatar = root.querySelector('.app-header .hd-avatar');
    if (!avatar) return;
    var name = avatar.querySelector('.hd-name');
    var copy = name && name.parentElement;
    if (!name || !copy) return;

    copy.classList.add('hd-avatar-copy');
    avatar.type = 'button';
    avatar.setAttribute('aria-expanded', String(avatar.classList.contains('is-expanded')));
    avatar.setAttribute('aria-label', (avatar.classList.contains('is-expanded') ? 'Hide' : 'Show') +
      ' full name for ' + name.textContent.trim());
    avatar.removeAttribute('data-action');
    avatar.removeAttribute('data-view');
  }

  if (config.portal === 'internal') {
    showStoredSmsFeedback();
    var internalApp = document.getElementById('app');
    if (internalApp) {
      internalApp.addEventListener('click', function (event) {
        var avatar = event.target.closest('.app-header .hd-avatar');
        if (!avatar) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        var expanded = avatar.classList.toggle('is-expanded');
        avatar.setAttribute('aria-expanded', String(expanded));
        var name = avatar.querySelector('.hd-name');
        avatar.setAttribute('aria-label', (expanded ? 'Hide' : 'Show') +
          ' full name for ' + (name ? name.textContent.trim() : 'your account'));
      }, true);
      internalApp.addEventListener('click', function (event) {
        var row = event.target.closest('tr.record-clickable-row');
        if (!row) return;
        var control = event.target.closest('a,button,input,select,textarea,label,[contenteditable="true"]');
        if (!control || control === row) return;
        var controlAction = control.closest('[data-action]');
        if (!controlAction || controlAction === row) event.stopImmediatePropagation();
      });
      var internalRowsObserver = new MutationObserver(function () {
        enhanceProfileAvatar(internalApp);
        enhanceInternalTables(internalApp);
        loadChannelStatus();
      });
      document.addEventListener('reset', function (event) {
        if (event.target.matches && event.target.matches('form[data-form="send-notif"]')) {
          window.setTimeout(loadChannelStatus, 20);
        }
      });
      loadChannelStatus();
      internalRowsObserver.observe(internalApp, { childList: true, subtree: true });
      enhanceProfileAvatar(internalApp);
      enhanceInternalTables(internalApp);
    }
  }

  document.addEventListener('submit', function (event) {
    var form = event.target.closest('form[data-form]');
    if (!form || config.portal !== 'internal') return;
    var type = form.getAttribute('data-form');
    var data = Object.fromEntries(new FormData(form).entries());
    if (type === 'send-notif') {
      delete data.aiTopic;
      delete data.aiDetails;
      // The pickup date is written into the message itself; it is not a separate field on the server.
      delete data.pickupDate;
    } else if (type === 'save-ann') {
      delete data.aiDetails;
    }
    if (event.submitter && event.submitter.name) {
      data[event.submitter.name] = event.submitter.value;
      if (event.submitter.name === 'saveMode') data.publishMode = event.submitter.value;
    }
    var actions = {
      login: 'internal_login',
      'create-account': 'create_account',
      'edit-staff': 'edit_account',
      'update-profile': 'update_profile',
      'save-ann': 'save_announcement',
      'update-status': 'update_request_status',
      'send-notif': 'send_notification'
    };
    if (!actions[type]) return;

    event.preventDefault();
    event.stopImmediatePropagation();
    if (type === 'edit-staff' || type === 'update-status' || type === 'save-ann') {
      // save-ann: without the id an edit was saved as a brand-new announcement.
      data.id = form.getAttribute('data-id') || '';
      if (type === 'save-ann' && !data.id) delete data.id;
    }
    if (type === 'update-status') {
      data.kind = form.getAttribute('data-kind') || '';
      // Processing uses the existing Process Request path: it starts the processing timer, or
      // keeps the one already running (no timestamps are reset).
      if (data.status === 'Processing') {
        internalSuccess('start_processing', { id: data.id });
        return;
      }
      // Rejected and Out for Release open the Notifications page with a draft for this request;
      // Staff review and edit it, choose SMS and/or email, and send it themselves.
      if (data.status === 'Rejected' || data.status === 'Out for Release') {
        var wanted = data.status;
        jsonRequest('update_request_status', data).then(function (result) {
          if (!result.data || result.data.status !== wanted) {
            notice('The request status was not updated to ' + wanted + '. Please try again.');
            return;
          }
          try {
            sessionStorage.setItem('smartAssessNotifDraft', JSON.stringify({ ref: data.id, kind: wanted === 'Rejected' ? 'rejected' : 'release' }));
            var saved = JSON.parse(localStorage.getItem('smartAssessMAOSystemV1') || '{}');
            saved.view = 'notifications';
            localStorage.setItem('smartAssessMAOSystemV1', JSON.stringify(saved));
          } catch (error) { /* the Notifications view still opens from its URL */ }
          window.location.assign('/internal.php?view=notifications');
        }).catch(function (error) {
          notice(error.message);
        });
        return;
      }
      jsonRequest('update_request_status', data).then(function (result) {
        var refreshRequest = window.SMART_ASSESS_STATUS_UPDATED;
        if (typeof refreshRequest !== 'function' || !refreshRequest(data, result.data)) {
          notice('The status was saved, but the request details could not be refreshed. Reload this page to see the latest details.');
          return;
        }
        notice(data.status === 'Rejected'
          ? 'Request ' + data.id + ' was rejected.'
          : 'Request ' + data.id + ' status updated to "' + data.status + '".', 'sent');
      }).catch(function (error) {
        notice(error.message);
      });
      return;
    }
    if (type === 'send-notif') {
      // One send per click: the button stays locked until the server answers.
      if (form.getAttribute('data-sending') === '1') return;
      // Staff must see who this goes to before it can be sent.
      if (form.getAttribute('data-recipient-ref') !== data.requestRef) {
        var refSelect = form.querySelector('select[name="requestRef"]');
        if (form.getAttribute('data-recipient-failed') === data.requestRef && refSelect) updateNotificationOwner(refSelect);
        notice('This request\'s contact details have not loaded yet. Nothing was sent. Check the recipient, then send again.');
        return;
      }
      var pickupField = form.querySelector('[data-pickup-field]');
      if (pickupField && !pickupField.hidden && form.elements.pickupDate && !form.elements.pickupDate.value) {
        notice('Choose the date the document will be available for pickup. Nothing was sent.');
        form.elements.pickupDate.focus();
        return;
      }
      var sendButton = form.querySelector('button[type="submit"]');
      var buttonText = sendButton ? sendButton.innerHTML : '';
      form.setAttribute('data-sending', '1');
      if (sendButton) {
        sendButton.disabled = true;
        sendButton.textContent = 'Sending…';
      }
      // After an update is sent, back to the dashboard (the next request).
      internalSuccess(actions[type], data, function (error) {
        if (error.code !== 'sms_unconfirmed') return false;
        showSmsOverride(form, data, error.message);
        return true;
      }, 'dashboard').finally(function () {
        form.removeAttribute('data-sending');
        if (sendButton) {
          sendButton.disabled = false;
          sendButton.innerHTML = buttonText;
        }
      });
      return;
    }
    internalSuccess(actions[type], data);
  }, true);
})();
