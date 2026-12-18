import React, { useEffect } from 'react';
import { api } from '../api/client';

export const HeadTagsInjector: React.FC = () => {
  useEffect(() => {
    let isMounted = true;

    api.getSeoSettings()
      .then((res) => {
        if (!isMounted || !res.settings) return;
        const s = res.settings;
        const headHtml = document.head.innerHTML;
        const dummyValues = new Set([
          'google-site-verification=toufiqmotion2026seo',
          'toufiqmotion2026seo',
          'bing-verification-toufiq2026',
          'g-toufiq2026',
          'gtm-n9xyz77'
        ]);

        // 1. Google Site Verification (skip dummy seed values & strip prefix)
        if (s.google_site_verification && s.google_site_verification.trim()) {
          const val = s.google_site_verification.trim();
          let content = val.startsWith('<meta')
            ? val.match(/content=["']([^"']+)["']/i)?.[1] || val
            : val;
          if (content.toLowerCase().startsWith('google-site-verification=')) {
            content = content.slice('google-site-verification='.length).trim();
          }

          if (content && !dummyValues.has(content.toLowerCase()) && !dummyValues.has(val.toLowerCase())) {
            let meta = document.querySelector('meta[name="google-site-verification"]');
            if (!meta) {
              meta = document.createElement('meta');
              meta.setAttribute('name', 'google-site-verification');
              document.head.appendChild(meta);
            }
            meta.setAttribute('content', content);
          }
        }

        // 2. Bing Webmaster Verification (skip dummy seed value)
        if (s.bing_site_verification && s.bing_site_verification.trim()) {
          const val = s.bing_site_verification.trim();
          const content = val.startsWith('<meta')
            ? val.match(/content=["']([^"']+)["']/i)?.[1] || val
            : val;

          if (content && !dummyValues.has(content.toLowerCase())) {
            let meta = document.querySelector('meta[name="msvalidate.01"]');
            if (!meta) {
              meta = document.createElement('meta');
              meta.setAttribute('name', 'msvalidate.01');
              document.head.appendChild(meta);
            }
            meta.setAttribute('content', content);
          }
        }

        // 3. Google Analytics (GA4) — skip dummy seed value & avoid duplicate injection if SSR already added it
        if (s.google_analytics_id && s.google_analytics_id.trim()) {
          const gaId = s.google_analytics_id.trim();
          const gaScriptId = 'ga4-gtag-script';
          if (
            !dummyValues.has(gaId.toLowerCase()) &&
            !document.getElementById(gaScriptId) &&
            !headHtml.includes(`id=${gaId}`)
          ) {
            const gtagScript = document.createElement('script');
            gtagScript.id = gaScriptId;
            gtagScript.async = true;
            gtagScript.src = `https://www.googletagmanager.com/gtag/js?id=${gaId}`;
            document.head.appendChild(gtagScript);

            const inlineScript = document.createElement('script');
            inlineScript.id = 'ga4-inline-config';
            inlineScript.innerHTML = `
              window.dataLayer = window.dataLayer || [];
              function gtag(){dataLayer.push(arguments);}
              gtag('js', new Date());
              gtag('config', '${gaId}');
            `;
            document.head.appendChild(inlineScript);
          }
        }

        // 4. Custom Head Tags — avoid duplicate execution if PHP SSR already injected them
        if (s.custom_head_tags && s.custom_head_tags.trim() && !headHtml.includes('Custom User Head Code')) {
          const containerId = 'custom-user-head-tags';
          let container = document.getElementById(containerId);
          if (!container) {
            container = document.createElement('div');
            container.id = containerId;
            container.style.display = 'none';
            document.head.appendChild(container);
            container.innerHTML = s.custom_head_tags;

            // Execute any <script> tags present inside custom_head_tags
            Array.from(container.querySelectorAll('script')).forEach((oldScript) => {
              const newScript = document.createElement('script');
              Array.from(oldScript.attributes).forEach((attr) => newScript.setAttribute(attr.name, attr.value));
              newScript.appendChild(document.createTextNode(oldScript.innerHTML));
              oldScript.parentNode?.replaceChild(newScript, oldScript);
            });
          }
        }
      })
      .catch((err) => {
        console.warn('HeadTagsInjector error:', err);
      });

    return () => {
      isMounted = false;
    };
  }, []);

  return null;
};

