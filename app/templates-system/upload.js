// The upload page's one script, inlined by Html::page and allowed by its hash in the page's CSP (so any change to
// it changes the hash: nothing to update by hand). It only adds to the form, which works without it: dropping a
// file anywhere on the page, pasting an image, a preview, type and size checks before sending (a refused file costs
// no attempt), a progress bar, and the server's answer on the same page. The file goes as the raw request body,
// for which UploadController answers JSON.
(() => {
  'use strict';
  const form = document.getElementById('upload');
  if (!form || !window.XMLHttpRequest) {
    return;
  }
  const input = document.getElementById('file');
  const button = form.querySelector('button[type="submit"]');
  const chosen = document.getElementById('chosen');
  const thumb = document.getElementById('thumb');
  const name = document.getElementById('name');
  const progress = document.getElementById('progress');
  const status = document.getElementById('status');
  const attempts = document.getElementById('attempts');
  const heading = document.querySelector('h1');
  const drop = document.getElementById('drop');
  const maxBytes = Number(form.dataset.maxBytes);
  const maxSize = form.dataset.maxSize;
  // The server's list (MediaTypes): `accept` names images by type and other files by extension (browsers report
  // different types for the same CSV or ZIP); every accepted file name extension and the wording are here. That
  // includes the unchecked downloads the site lists itself (media.download_extensions): the page checks those by
  // name only, for early feedback; the server enforces the lists however the file is sent.
  const imageTypes = input.accept.split(',').filter((t) => !t.startsWith('.'));
  const extensions = JSON.parse(form.dataset.extensions);
  const typesText = form.dataset.types;

  let file = null;
  let preview = null;
  let busy = false;
  let closed = false;

  document.getElementById('hint').hidden = false;
  // The chosen file is kept in `file`; a refused choice empties the input, whose own `required` check would
  // then get in the way of the messages below. Submit checks instead.
  form.noValidate = true;

  // Same wording as MediaProcessor::humanBytes.
  const human = (n) => {
    const short = (x) => x.toFixed(1).replace(/\.0$/, '');
    if (n >= 1000000) {
      return short(n / 1000000) + ' MB';
    }
    return n >= 10000 ? short(n / 1000) + ' kB' : n + ' bytes';
  };

  const say = (text, error) => {
    status.textContent = text;
    status.toggleAttribute('data-error', Boolean(error));
  };

  const extensionOf = (f) => (f.name && f.name.includes('.') ? f.name.split('.').pop().toLowerCase() : '');

  const typeOf = (f) => f.type || extensions[extensionOf(f)] || '';

  // Only saves an attempt: the server decides from the content. A known extension, an accepted image type, or a
  // name without an extension whose type is accepted (a PDF saved as "report").
  const acceptable = (f) => {
    const ext = extensionOf(f);
    if (Object.prototype.hasOwnProperty.call(extensions, ext) || imageTypes.includes(f.type)) {
      return true;
    }
    return ext === '' && Object.values(extensions).includes(f.type);
  };

  const clear = () => {
    file = null;
    if (preview) {
      URL.revokeObjectURL(preview);
      preview = null;
    }
    thumb.hidden = true;
    thumb.removeAttribute('src');
    chosen.hidden = true;
    input.value = '';
  };

  const choose = (f) => {
    if (busy || closed) {
      return;
    }
    clear();
    const type = typeOf(f);
    if (!acceptable(f)) {
      say('This file type is not accepted: choose ' + typesText + '. Nothing was sent.', true);
      return;
    }
    if (f.size > maxBytes) {
      say('This file is ' + human(f.size) + '; the limit is ' + maxSize + '. Please choose a smaller file. Nothing was sent.', true);
      return;
    }
    if (f.size === 0) {
      say('This file is empty. Nothing was sent.', true);
      return;
    }
    file = f;
    if (input.files.length !== 1 || input.files[0] !== f) {
      // Show a dropped or pasted file's name in the input too (it is not what gets sent).
      try {
        const dt = new DataTransfer();
        dt.items.add(f);
        input.files = dt.files;
      } catch (e) {
        // An older browser: the preview below still names the file.
      }
    }
    if (type.startsWith('image/')) {
      preview = URL.createObjectURL(f);
      thumb.src = preview;
      thumb.hidden = false;
    }
    name.textContent = (f.name || 'Pasted image') + ' (' + human(f.size) + ')';
    chosen.hidden = false;
    say('Ready to upload. Check that this is the right file, then press Upload.', false);
  };

  // Ends the page's use: the link is done, gone or out of attempts.
  const close = (title, text, error) => {
    closed = true;
    busy = false;
    if (title) {
      heading.textContent = title;
      document.title = title;
    }
    clear();
    drop.hidden = true;
    progress.hidden = true;
    button.hidden = true;
    say(text, error);
  };

  const rejectedWith = (message, attemptsLeft) => {
    const left = Number(attemptsLeft) || 0;
    attempts.textContent = String(left);
    if (left > 0) {
      busy = false;
      progress.hidden = true;
      button.disabled = false;
      clear();
      say(message + ' Attempts left: ' + left + '. Choose another file.', true);
    } else {
      close('Not uploaded', message + ' This upload link cannot be used again. Ask the chat for a new one.', true);
    }
  };

  // What the status route can say about a refusal, when the POST's own answer (with its message) was lost.
  const reasons = {
    unsupported_type: 'The file is not of an accepted type.',
    too_large: 'The file is too large; the limit is ' + maxSize + '.',
    type_mismatch: 'The file content does not match its type.',
    too_many_pixels: 'The image has too many pixels.',
    corrupt: 'The file is damaged or could not be read.',
    empty: 'The file did not arrive completely.',
    too_many_entries: 'This archive lists too many files to check.',
    server_error: 'The server could not process the file.',
    storage_error: 'The media storage refused the file.',
    invalid_alt: 'The description for this file does not fit.',
    not_allowed: 'Your account is no longer allowed to upload to this site.',
  };
  const reasonText = (reason) => (Object.prototype.hasOwnProperty.call(reasons, reason) ? reasons[reason] : 'The file was not accepted.');

  // The POST's answer was lost (connection dropped, a gateway timeout), but the server may still be checking the
  // file and keeps its outcome: ask for it every few seconds.
  const POLL_MS = 3000;
  const POLL_LIMIT_MS = 20 * 60 * 1000;
  const pollOutcome = () => {
    const started = Date.now();
    let waiting = 0;
    let errors = 0;
    say('Uploaded, now checking the file…', false);
    const next = () => setTimeout(ask, POLL_MS);
    const handle = (body) => {
      errors = 0;
      const state = body && body.status;
      waiting = state === 'waiting' ? waiting + 1 : 0;
      if (state === 'done') {
        close('Uploaded', 'Uploaded. You can go back to the chat.', false);
      } else if (state === 'rejected') {
        rejectedWith(reasonText(body.reason), body.attempts_left);
      } else if (state === 'processing' && Date.now() - started < POLL_LIMIT_MS) {
        next();
      } else if (state === 'waiting' && waiting < 2) {
        next();
      } else {
        failed();
      }
    };
    const ask = () => {
      const xhr = new XMLHttpRequest();
      xhr.open('GET', '/upload/status' + window.location.search);
      xhr.addEventListener('load', () => {
        let body = null;
        try {
          body = JSON.parse(xhr.responseText);
        } catch (e) {
          body = null;
        }
        if (xhr.status === 200 && body) {
          handle(body);
        } else if (xhr.status === 410) {
          failed();
        } else {
          retry();
        }
      });
      xhr.addEventListener('error', () => retry());
      xhr.addEventListener('timeout', () => retry());
      xhr.timeout = 30000;
      xhr.send();
    };
    const retry = () => {
      errors++;
      if (errors >= 3) {
        failed();
      } else {
        next();
      }
    };
    next();
  };

  // A lost connection, a timeout or a gateway error says nothing about the outcome.
  const lost = (status) => status === 0 || status === 502 || status === 503 || status === 504;

  const answered = (xhr) => {
    let body = null;
    try {
      body = JSON.parse(xhr.responseText);
    } catch (e) {
      body = null;
    }
    const state = body && body.status;
    if (xhr.status === 201 && state === 'done') {
      close('Uploaded', 'Uploaded. You can go back to the chat.', false);
      return;
    }
    // A 502 that says `rejected` comes from the server itself (the media storage refused the file), not a gateway.
    if ((xhr.status === 422 || xhr.status === 502) && state === 'rejected') {
      rejectedWith(body.message, body.attempts_left);
      return;
    }
    if (lost(xhr.status) || (xhr.status === 409 && state === 'processing')) {
      pollOutcome();
      return;
    }
    if ((xhr.status === 410 || xhr.status === 403) && body && body.message) {
      close(xhr.status === 410 ? 'Upload link not valid' : 'Upload refused', body.message, true);
      return;
    }
    failed();
  };

  // We cannot tell whether the attempt was counted: reloading the page shows the attempts really left.
  const failed = () => {
    close('Not uploaded', '', true);
    status.textContent = 'The upload did not go through. ';
    const again = document.createElement('a');
    again.href = window.location.href;
    again.textContent = 'Reload this page to try again.';
    status.appendChild(again);
  };

  // Opened while a file sent with this link is still being checked (the page was closed or the answer lost).
  if (form.dataset.processing) {
    busy = true;
    button.disabled = true;
    pollOutcome();
  }

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    if (busy || closed) {
      return;
    }
    if (!file) {
      say('Choose a file first.', true);
      return;
    }
    busy = true;
    button.disabled = true;
    progress.value = 0;
    progress.hidden = false;
    say('Uploading…', false);
    const xhr = new XMLHttpRequest();
    xhr.open('POST', form.action);
    // Never multipart/form-data, so the server answers JSON. It decides the type from the content itself.
    xhr.setRequestHeader('Content-Type', typeOf(file) || 'application/octet-stream');
    if (file.name) {
      // Stored files for download keep this name (cleaned by the server); a pasted image has none.
      xhr.setRequestHeader('X-File-Name', encodeURIComponent(file.name));
    }
    xhr.upload.addEventListener('progress', (p) => {
      if (p.lengthComputable) {
        progress.value = Math.round((p.loaded / p.total) * 100);
      }
    });
    xhr.upload.addEventListener('load', () => {
      progress.value = 100;
      say('Uploaded, now checking the file…', false);
    });
    xhr.addEventListener('load', () => answered(xhr));
    xhr.addEventListener('error', pollOutcome);
    xhr.addEventListener('abort', pollOutcome);
    xhr.addEventListener('timeout', pollOutcome);
    xhr.send(file);
  });

  input.addEventListener('change', () => {
    if (input.files.length === 1) {
      choose(input.files[0]);
    }
  });

  // Dropping anywhere on the page. The counter keeps the highlight while the pointer crosses child elements.
  let depth = 0;
  const hasFiles = (e) => e.dataTransfer && Array.from(e.dataTransfer.types).includes('Files');
  document.addEventListener('dragenter', (e) => {
    if (hasFiles(e)) {
      depth++;
      drop.toggleAttribute('data-dragging', !busy && !closed);
    }
  });
  document.addEventListener('dragleave', (e) => {
    if (hasFiles(e) && --depth <= 0) {
      depth = 0;
      drop.removeAttribute('data-dragging');
    }
  });
  document.addEventListener('dragover', (e) => {
    if (hasFiles(e)) {
      e.preventDefault();
      e.dataTransfer.dropEffect = busy || closed ? 'none' : 'copy';
    }
  });
  document.addEventListener('drop', (e) => {
    if (!hasFiles(e)) {
      return;
    }
    e.preventDefault();
    depth = 0;
    drop.removeAttribute('data-dragging');
    const files = e.dataTransfer.files;
    if (files.length > 1) {
      if (!busy && !closed) {
        say('Drop one file at a time. This link takes one file.', true);
      }
      return;
    }
    if (files.length === 1) {
      choose(files[0]);
    }
  });

  document.addEventListener('paste', (e) => {
    const files = e.clipboardData ? e.clipboardData.files : [];
    if (files.length >= 1) {
      e.preventDefault();
      choose(files[0]);
    }
  });
})();
