document.querySelectorAll('[data-preview-form]').forEach(form => form.addEventListener('submit', event => {
  event.preventDefault();
  if (!form.reportValidity()) return;
  const notice = document.querySelector('#auth-form-notice');
  notice.hidden = false;
  notice.textContent = 'Thanks for trying this page. This is a frontend preview: no account was created and no credentials were saved. Authentication will be implemented with PHP sessions and the database in the backend phase.';
  form.reset();
}));
