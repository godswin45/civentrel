function prefersReducedMotion() {
  return typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function openSidebarAccordion(el, chevron) {
  if (!el) return;
  if (chevron) chevron.classList.add('rotate-180');

  if (prefersReducedMotion()) {
    el.classList.remove('hidden');
    el.style.maxHeight = '';
    el.style.opacity = '';
    return;
  }

  el.dataset.accordionState = 'open';
  el.classList.remove('hidden');
  el.style.maxHeight = '0px';
  el.style.opacity = '0';
  void el.offsetHeight;
  el.style.maxHeight = el.scrollHeight + 'px';
  el.style.opacity = '1';

  const onEnd = (e) => {
    if (e.propertyName !== 'max-height') return;
    el.removeEventListener('transitionend', onEnd);
    if (el.dataset.accordionState === 'open') {
      el.style.maxHeight = 'none';
    }
  };
  el.addEventListener('transitionend', onEnd);
}

function closeSidebarAccordion(el, chevron) {
  if (!el) return;
  if (chevron) chevron.classList.remove('rotate-180');
  if (el.classList.contains('hidden')) return;

  if (prefersReducedMotion()) {
    el.classList.add('hidden');
    el.style.maxHeight = '';
    el.style.opacity = '';
    return;
  }

  el.dataset.accordionState = 'closed';
  el.style.maxHeight = el.scrollHeight + 'px';
  el.style.opacity = '1';
  void el.offsetHeight;
  el.style.maxHeight = '0px';
  el.style.opacity = '0';

  const onEnd = (e) => {
    if (e.propertyName !== 'max-height') return;
    el.removeEventListener('transitionend', onEnd);
    if (el.dataset.accordionState === 'closed') {
      el.classList.add('hidden');
      el.style.maxHeight = '';
      el.style.opacity = '';
    }
  };
  el.addEventListener('transitionend', onEnd);
}

function toggleDropdown(id, chevronId) {
  const dropdown = document.getElementById(id);
  const chevron = document.getElementById(chevronId);
  if (!dropdown) return;

  const pairs = [
    ['budgetDropdown', 'budgetChevron'],
    ['businessTaxDropdown', 'businessTaxChevron'],
    ['userDropdown', 'userChevron'],
    ['roleDropdown', 'roleChevron'],
    ['deptDropdown', 'deptChevron'],
    ['citizenDropdown', 'citizenChevron'],
    ['scholarshipDropdown', 'scholarshipChevron'],
    ['auditDropdown', 'auditChevron'],
  ];

  pairs.forEach(([dId, cId]) => {
    if (dId !== id) {
      closeSidebarAccordion(document.getElementById(dId), document.getElementById(cId));
    }
  });

  if (dropdown.classList.contains('hidden') || dropdown.dataset.accordionState === 'closed') {
    openSidebarAccordion(dropdown, chevron);
  } else {
    closeSidebarAccordion(dropdown, chevron);
  }
}
