# Known Issues & Third-Party Plugin Quirks

This document tracks known edge cases, third-party plugin conflicts, and environment-specific quirks for developer reference. This file is excluded from all release archives via `/dev` in `.distignore`.

---

## 1. Description Preview Modal Hidden by Rogue Third-Party CSS

### Symptoms
- Clicking "View AI desc" in the WooCommerce Products table (`page=wpcmt-aisays-table`) makes a successful AJAX call (HTTP 200 OK with description JSON).
- The modal element `#wpcmt-aisays-modal` exists in DOM, has classes `modal is-active`, and `#wpcmt-aisays-content` contains the description HTML.
- The modal is not visible anywhere on screen.

### Root Cause
- An active third-party plugin (e.g. Buy Me a Coffee via `buy-me-a-coffee-admin.css`) loads an unscoped global stylesheet rule in the WordPress admin:
  ```css
  .modal, .modal2 {
      position: fixed;
      top: 0px;
      left: 0px;
      z-index: 99;
      visibility: hidden;
      width: 100%;
      height: 100%;
      background-color: rgba(0, 0, 0, 0.6);
      opacity: 0;
      transition: 0.2s;
      transform: scale(1.05);
  }
  ```
- Bulma 1.0 modal CSS only manages `display` (`none` vs `flex`) and does not declare `visibility`, `opacity`, or `transform`.
- Because CSS specificity only resolves conflicts between identical properties, the third-party `visibility: hidden; opacity: 0;` properties bleed through without competition.

### Resolution / Shield (if needed)
If this needs to be defended against in CSS, add to `assets/admin-overrides.css`:
```css
#wpcmt-aisays-modal.is-active,
.comet-aisays .modal.is-active {
    display: flex !important;
    visibility: visible !important;
    opacity: 1 !important;
    transform: none !important;
    transition: none !important;
}
```
