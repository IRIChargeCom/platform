/**
 * Custom GSAP Animations - Woodmart Child Digikala
 * Hardware-accelerated, performance-optimized premium animations
 */

document.addEventListener("DOMContentLoaded", function () {
    // Safety check: verify GSAP is enqueued correctly
    if (typeof gsap === "undefined") {
        console.warn("GSAP is not loaded. Skipping custom animations.");
        return;
    }

    // Register ScrollTrigger plugin
    if (typeof ScrollTrigger !== "undefined") {
        gsap.registerPlugin(ScrollTrigger);
    }

    // Detect device screen size for mobile responsiveness/performance
    const isMobile = window.innerWidth <= 768;

    // 1. Staggered Category Grid Entrance (Home Page / Shop Page)
    const categorySelector = ".categories-card-layout .wd-cat, .wd-category, .product-category";
    if (document.querySelectorAll(categorySelector).length > 0) {
        gsap.from(categorySelector, {
            duration: isMobile ? 0.5 : 0.8,
            y: isMobile ? 15 : 30,
            scale: 0.95,
            opacity: 0,
            stagger: isMobile ? 0.05 : 0.1,
            ease: "power2.out",
            clearProps: "all" // clear inline styles after animation completes
        });
    }

    // 2. Scroll-Triggered Product Cards Entrance
    const productCardSelector = ".product-grid-item, .product.type-product";
    const productCards = document.querySelectorAll(productCardSelector);

    if (productCards.length > 0 && typeof ScrollTrigger !== "undefined") {
        // Optimize for mobile: process in batch or use simple stagger instead of individual triggers
        if (isMobile) {
            // Mobile: Simpler fade-in for scroll optimization
            productCards.forEach((card) => {
                gsap.from(card, {
                    scrollTrigger: {
                        trigger: card,
                        start: "top 95%",
                        toggleActions: "play none none none"
                    },
                    duration: 0.4,
                    opacity: 0,
                    y: 10,
                    ease: "power1.out",
                    clearProps: "all"
                });
            });
        } else {
            // Desktop: Premium staggered slide-up when entering viewport
            productCards.forEach((card) => {
                gsap.from(card, {
                    scrollTrigger: {
                        trigger: card,
                        start: "top 90%",
                        toggleActions: "play none none none"
                    },
                    duration: 0.6,
                    opacity: 0,
                    y: 25,
                    ease: "power2.out",
                    clearProps: "all"
                });
            });
        }
    }

    // 3. Single Product Page Entrance Animation
    if (document.body.classList.contains("single-product")) {
        // Slide in product image gallery from the side (RTL check)
        const isRTL = document.documentElement.dir === "rtl";
        const gallerySelector = ".woocommerce-product-gallery, .product-images";
        const summarySelector = ".summary.entry-summary";

        if (document.querySelector(gallerySelector)) {
            gsap.from(gallerySelector, {
                duration: isMobile ? 0.6 : 0.9,
                x: isMobile ? 0 : (isRTL ? 40 : -40), // Slide in opposite directions depending on text dir
                y: isMobile ? 20 : 0,
                opacity: 0,
                ease: "power3.out",
                clearProps: "all"
            });
        }

        // Stagger summary elements (Title, Price, Add to Cart button, etc.)
        if (document.querySelector(summarySelector)) {
            const summaryChildren = document.querySelectorAll(summarySelector + " > *");
            gsap.from(summaryChildren, {
                duration: 0.6,
                y: 15,
                opacity: 0,
                stagger: 0.08,
                ease: "power2.out",
                clearProps: "all"
            });
        }
    }

    // 4. Scroll-Triggered Section Reveals for Digikala Layouts
    if (typeof ScrollTrigger !== "undefined") {
        const revealSections = document.querySelectorAll(".dk-deals-section, .dk-categories-section, .dk-showcase-section");
        revealSections.forEach((sec) => {
            gsap.from(sec, {
                scrollTrigger: {
                    trigger: sec,
                    start: "top 88%",
                    toggleActions: "play none none none"
                },
                duration: isMobile ? 0.6 : 0.9,
                opacity: 0,
                y: isMobile ? 20 : 40,
                ease: "power2.out",
                clearProps: "all"
            });
        });
    }
});
