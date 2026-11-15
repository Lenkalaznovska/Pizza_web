# 🍕 Pizzerie San Marino Kladno – High-Performance Commercial Web

A blazing-fast, conversion-optimized commercial website and online ordering hub for **Pizzerie San Marino Kladno** (operating since 1994). Engineered from scratch with **100% Vanilla HTML5, CSS3, and ES6+ JavaScript**, this project achieves maximum performance, strict security, and top-tier Technical SEO with **zero external framework dependencies**.

👉 **[Live Production Website (www.pizzakladno.cz)](https://www.pizzakladno.cz/)**

<p align="center">
  <!-- Replace src with your desktop hero screenshot -->
  <img width="1884" height="972" alt="Pizzerie San Marino Desktop Hero" src="https://www.pizzakladno.cz/images/pizzerie-san-marino-kladno-nabidka-jidla.webp" />
</p>

---

## ✨ Key Features

- **High-Conversion E-Commerce Hub**: Direct deep-linking integration with the **Speedlo** ordering ecosystem, iOS App Store, and Google Play Store.
- **Dynamic Real-Time Opening Hours**: Automatically detects the current day of the week, highlights today's schedule in the footer, and dynamically syncs live opening and delivery hours (or `ZAVŘENO` status) into the top hero banner.
- **Interactive Marketing & Promo System**: Session-aware promotional modal (`sessionStorage`) featuring one-click discount code copying via the native **Clipboard API** (`navigator.clipboard`).
- **Custom Touch-Enabled Carousels**: Lightweight, dependency-free sliders for the hero section, customer reviews, and food galleries with hardware-accelerated CSS transitions and mobile swipe gesture support (`touchstart` / `touchend`).
- **Interactive Menu Cards**: Glassmorphism UI cards with direct product links, dynamic badges, and custom SVG spicy indicators.
- **Accessibility (a11y) First**: Full keyboard navigation support (`tabindex`, `Enter`/`Space` key handlers for tooltips), semantic ARIA attributes, and `@media (prefers-reduced-motion: reduce)` support for motion-sensitive users.
- **Fluid Responsive Design**: Built with modern CSS Grid, Flexbox, `100svh` mobile viewports, and fluid `clamp()` typography scaling seamlessly from 320px smartphones to 4K displays.

---

## 🛠️ Technologies & Architecture

This project is architected as an ultra-fast, single-file production build (`index.html`) designed to eliminate render-blocking resources and maximize **Google Core Web Vitals (LCP, CLS, INP)**.

### 🖥️ Frontend Stack
- **Semantic HTML5** – Structured for screen readers and search engine crawlers (`<header>`, `<main>`, `<section>`, `<article>`, `<footer>`).
- **Modern CSS3 (Zero Frameworks)** – Custom properties (CSS Variables), CSS Grid, Flexbox, Glassmorphism (`linear-gradient` & borders), CSS `mask-image` icon rendering, and hardware-accelerated keyframe animations.
- **Vanilla JavaScript (ES6+)** – Strict mode (`"use strict"`), DOM manipulation, `matchMedia` responsive observers, Passive Event Listeners, Clipboard API, and `sessionStorage` state management.

### 🔍 SEO & Security
- **Schema.org JSON-LD** – Rich structured data for `Restaurant`, including `GeoCoordinates`, `OpeningHoursSpecification`, `AggregateRating`, and direct `OrderAction` entry points.
- **Content Security Policy (CSP)** – Strict HTTP-equiv CSP header utilizing cryptographic **SHA-256 script hashing**, `require-trusted-types-for 'script'`, and `upgrade-insecure-requests`.
- **Open Graph & Twitter Cards** – Complete social media metadata for rich link previews across Facebook, Instagram, and X.

---

## 🧠 Engineering Concepts & Skills Demonstrated

### 1. Extreme Web Performance & Core Web Vitals (LCP / CLS / INP)
- **Critical Rendering Path Optimization**: All CSS and JavaScript are minified and inlined to achieve **0 render-blocking network requests**.
- **Resource Prioritization**: Uses `<link rel="preconnect">`, `<link rel="preload" as="font" crossorigin>`, and `fetchpriority="high" loading="eager" decoding="sync"` on the Largest Contentful Paint (LCP) hero image.
- **Zero Layout Shift (CLS = 0)**: Explicit `width`, `height`, and CSS `aspect-ratio` declarations on all media elements, paired with offscreen `loading="lazy"` and `decoding="async"`.
- **CSS Containment & GPU Acceleration**: Uses `contain: layout style paint` and `will-change: transform, opacity` on sliders and animations to maintain a locked 60 FPS frame rate.
- **Zero-Request Icon System**: All vector icons are encoded as inline SVG Data URIs inside CSS variables and rendered via `-webkit-mask` / `mask`, eliminating external icon font requests.
- **Font Subsetting**: Custom `@font-face` declarations split by `unicode-range` (`latin` and `latin-ext`) in `woff2` format.

### 2. Custom Responsive Carousel Engine (No External Libraries)
Instead of loading heavy third-party libraries like Swiper.js (~140 KB), the project implements a custom ~30-line reactive carousel engine:
- Combines JavaScript `window.matchMedia` listeners with CSS custom properties (`--per-view`, `--idx`).
- Calculates slide offsets directly on the GPU via `transform: translate3d(calc(var(--idx) * -1 * (100% + 20px) / var(--per-view)), 0, 0)`.
- Implements passive touch listeners (`{ passive: true }`) for smooth mobile swipe gestures without blocking main-thread scrolling.

### 3. Application Security (Defense-in-Depth)
- **Cryptographic CSP**: Blocks unauthorized inline scripts and XSS injection by enforcing a SHA-256 hash (`'sha256-FksB4o7YZdpT8MLa0eQEXmivd2abcnC03qJfBvgSIX0='`) and Trusted Types.
- **Safe External Navigation**: All third-party links enforce `rel="noopener noreferrer"` to prevent `window.opener` tabnabbing attacks.

### 4. Technical SEO & Local Business Optimization
- **Rich Snippets (`application/ld+json`)**: Provides search engines with machine-readable data about cuisine types, price range, GPS coordinates, phone number, and direct ordering links.
- **Semantic Localization**: Proper `canonical` tags, `hreflang="cs"`, and descriptive keyword-rich `alt` attributes for image search indexing.

---

## 📊 Performance & Audit Highlights

| Metric / Category | Implementation Strategy | Target Score |
| :--- | :--- | :--- |
| **Performance** | Preloaded LCP WebP image, inline critical CSS, zero external JS libraries, `contain: layout style paint` | **99 – 100 / 100** |
| **Accessibility (a11y)** | Keyboard-navigable tooltips, ARIA labels, high contrast ratios, `prefers-reduced-motion` | **100 / 100** |
| **Best Practices** | Strict Content-Security-Policy (SHA-256), `noopener noreferrer`, modern WebP assets, HTTPS upgrade | **100 / 100** |
| **Technical SEO** | JSON-LD `Restaurant` Schema, Open Graph, canonical URLs, semantic headings (`h1`–`h4`) | **100 / 100** |

---

## 🚀 Quick Setup & Deployment

Because the project is built with zero external build dependencies, it can be deployed anywhere in seconds:

1. Clone the repository:
   ```bash
   git clone [https://github.com/your-username/pizzakladno-web.git](https://github.com/your-username/pizzakladno-web.git)
   ```
2. Open `index.html` directly in any browser or serve it via a local development server (e.g., VS Code Live Server, XAMPP, or Nginx/Apache).
3. For production deployment, upload `index.html`, legal PDF documents, and the `images/` directory (`*.webp`) to any static web host or CDN.

---

## 👩‍💻 Author

Designed, engineered, and optimized for production by **Lenka Lážnovská**.
