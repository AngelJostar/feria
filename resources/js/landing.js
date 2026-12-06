/* Feria landing: progressive enhancement only. No transactions or data collection. */
(() => {
  'use strict';

  function init() {
    const walletUrl = document.body.dataset.walletUrl;
    const menuToggle = document.querySelector('#menu-toggle');
    const menu = document.querySelector('#site-menu');

    const setMenuOpen = (open) => {
      if (!menuToggle || !menu) return;
      menuToggle.setAttribute('aria-expanded', String(open));
      menuToggle.setAttribute('aria-label', open ? 'Cerrar menú' : 'Abrir menú');
      menu.classList.toggle('is-open', open);
      menu.dataset.open = String(open);
    };

    menuToggle?.addEventListener('click', () => {
      setMenuOpen(menuToggle.getAttribute('aria-expanded') !== 'true');
    });

    document.querySelectorAll('[data-close-menu]').forEach((link) => {
      link.addEventListener('click', () => setMenuOpen(false));
    });

    document.addEventListener('click', (event) => {
      if (!menu || !menuToggle || menuToggle.getAttribute('aria-expanded') !== 'true') return;
      if (!menu.contains(event.target) && !menuToggle.contains(event.target)) setMenuOpen(false);
    });

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && menuToggle?.getAttribute('aria-expanded') === 'true') {
        setMenuOpen(false);
        menuToggle.focus();
      }
    });

    const wallet = document.querySelector('#wallet-demo');
    const assetTabs = [...(wallet?.querySelectorAll('.asset-tab[data-asset]') || [])];
    const assetPanel = document.querySelector('#wallet-asset-panel');
    const assetData = {
      USDC: { balance: '1,250.00', unit: 'USDC', description: 'Datos ilustrativos' },
      USDT: { balance: '850.00', unit: 'USDT', description: 'Datos ilustrativos' },
      'MX$': { balance: '—', unit: 'MX$', description: 'En desarrollo' },
    };

    if (assetTabs.length) {
      const tabList = assetTabs[0].closest('[role="tablist"]') || assetTabs[0].parentElement;
      tabList?.setAttribute('role', 'tablist');
      tabList?.setAttribute('aria-orientation', 'vertical');
      if (tabList && !tabList.hasAttribute('aria-label')) tabList.setAttribute('aria-label', 'Activos de ejemplo');

      const selectAsset = (tab, moveFocus = false) => {
        const data = assetData[tab.dataset.asset];
        if (!data) return;

        assetTabs.forEach((item, index) => {
          if (!item.id) item.id = `wallet-asset-tab-${index}`;
          item.setAttribute('role', 'tab');
          item.setAttribute('aria-selected', String(item === tab));
          item.tabIndex = item === tab ? 0 : -1;
          item.classList.toggle('is-active', item === tab);
          if (assetPanel) item.setAttribute('aria-controls', assetPanel.id);
        });

        const balance = document.querySelector('#wallet-balance');
        const unit = document.querySelector('#wallet-unit');
        const description = document.querySelector('#wallet-asset-description');
        if (balance) balance.textContent = data.balance;
        if (unit) unit.textContent = data.unit;
        if (description) description.textContent = data.description;
        if (assetPanel) {
          assetPanel.setAttribute('role', 'tabpanel');
          assetPanel.setAttribute('aria-labelledby', tab.id);
        }
        if (moveFocus) tab.focus();
      };

      assetTabs.forEach((tab, index) => {
        tab.addEventListener('click', () => selectAsset(tab));
        tab.addEventListener('keydown', (event) => {
          let nextIndex;
          if (event.key === 'ArrowDown' || event.key === 'ArrowRight') nextIndex = (index + 1) % assetTabs.length;
          if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') nextIndex = (index - 1 + assetTabs.length) % assetTabs.length;
          if (event.key === 'Home') nextIndex = 0;
          if (event.key === 'End') nextIndex = assetTabs.length - 1;
          if (nextIndex === undefined) return;
          event.preventDefault();
          selectAsset(assetTabs[nextIndex], true);
        });
      });

      selectAsset(assetTabs.find((tab) => tab.getAttribute('aria-selected') === 'true') || assetTabs[0]);
    }

    const overview = document.querySelector('#wallet-overview');
    const actionView = document.querySelector('#wallet-action-view');
    const walletBack = document.querySelector('#wallet-back');
    let lastWalletAction = null;

    const walletViews = {
      send: {
        title: 'Manda una feria.',
        copy: 'Elige un contacto o una billetera. Revisa los datos antes de confirmar.',
      },
      receive: {
        title: 'Recibe tu feria.',
        copy: 'Comparte tu dirección o tu QR desde la billetera Feria.',
      },
    };

    document.querySelectorAll('[data-wallet-action]').forEach((button) => {
      button.addEventListener('click', () => {
        const view = walletViews[button.dataset.walletAction];
        if (!view || !overview || !actionView) return;
        const title = document.querySelector('#wallet-action-title');
        const copy = document.querySelector('#wallet-action-copy');
        const note = document.querySelector('#wallet-action-note');
        if (title) title.textContent = view.title;
        if (copy) copy.textContent = view.copy;
        if (note) note.textContent = 'Vista ilustrativa. Continúa en tu billetera para operar.';
        lastWalletAction = button;
        overview.hidden = true;
        actionView.hidden = false;
        walletBack?.focus({ preventScroll: true });
      });
    });

    walletBack?.addEventListener('click', () => {
      if (!overview || !actionView) return;
      actionView.hidden = true;
      overview.hidden = false;
      lastWalletAction?.focus({ preventScroll: true });
    });

    const dialog = document.querySelector('#info-dialog');
    const dialogTitle = document.querySelector('#dialog-title');
    const dialogContent = document.querySelector('#dialog-content');
    let dialogTrigger = null;

    const dialogData = {
      mx: {
        title: 'MX$. La cripto de Feria.',
        paragraphs: [
          'MX$ forma parte de la propuesta del ecosistema Feria y se encuentra en desarrollo.',
          'Su disponibilidad y características se confirmarán en la billetera.',
        ],
        link: 'Conocer la billetera',
      },
      business: {
        title: 'Feria para tu negocio.',
        paragraphs: ['Cobros y pagos con todo a la vista.'],
        items: ['Cobros con QR o enlace.', 'Pagos a proveedores.', 'Pagos por lote.'],
        closing: 'Consulta la disponibilidad de cada servicio en la billetera Feria.',
        link: 'Ir a Feria',
      },
      help: {
        title: 'Hablemos de Feria.',
        paragraphs: [
          'Para acceder a tu cuenta y consultar ayuda sobre tus operaciones, entra a la billetera Feria.',
          'Desde ahí puedes revisar tus movimientos y el detalle de cada operación.',
        ],
        link: 'Ir a la billetera',
      },
      terms: {
        title: 'Información de uso.',
        paragraphs: [
          'Esta página presenta información general de Feria. Las imágenes, los saldos y los movimientos de ejemplo son ilustrativos.',
          'Las operaciones se realizan en la billetera, conforme a sus condiciones y a la disponibilidad de cada servicio.',
        ],
        link: 'Consultar la billetera',
      },
      privacy: {
        title: 'Tu privacidad.',
        paragraphs: [
          'Esta landing no solicita datos personales ni información financiera. No incluye formularios ni herramientas de analítica propias.',
          'Al abrir la billetera o un servicio externo, consulta su aviso de privacidad.',
        ],
        link: 'Ir a la billetera',
      },
    };

    const appendText = (parent, tagName, text) => {
      const node = document.createElement(tagName);
      node.textContent = text;
      parent.append(node);
      return node;
    };

    document.querySelectorAll('[data-dialog]').forEach((trigger) => {
      trigger.addEventListener('click', () => {
        const content = dialogData[trigger.dataset.dialog];
        if (!content || !dialog || !dialogTitle || !dialogContent) return;
        dialogTrigger = trigger;
        dialogTitle.textContent = content.title;
        dialogContent.replaceChildren();
        content.paragraphs.forEach((text) => appendText(dialogContent, 'p', text));
        if (content.items) {
          const list = document.createElement('ul');
          content.items.forEach((text) => appendText(list, 'li', text));
          dialogContent.append(list);
        }
        if (content.closing) appendText(dialogContent, 'p', content.closing);
        const link = appendText(dialogContent, 'a', content.link);
        link.href = walletUrl;
        link.className = 'text-link';
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.style.marginTop = '24px';
        link.style.display = 'inline-block';
        setMenuOpen(false);
        if (dialog.open) return;
        dialog.showModal();
        document.body.classList.add('dialog-open');
      });
    });

    const closeDialog = () => {
      if (dialog?.open) dialog.close();
    };

    dialog?.querySelectorAll('[data-dialog-close]').forEach((button) => {
      button.addEventListener('click', closeDialog);
    });

    dialog?.addEventListener('click', (event) => {
      if (event.target !== dialog) return;
      const bounds = dialog.getBoundingClientRect();
      const outside = event.clientX < bounds.left || event.clientX > bounds.right
        || event.clientY < bounds.top || event.clientY > bounds.bottom;
      if (outside) closeDialog();
    });

    dialog?.addEventListener('close', () => {
      document.body.classList.remove('dialog-open');
      if (dialogTrigger?.isConnected) dialogTrigger.focus({ preventScroll: true });
      dialogTrigger = null;
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
  } else {
    init();
  }
})();
