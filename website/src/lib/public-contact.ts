import { cache } from 'react';
import { CONTACT_EMAIL, SOCIAL_URLS } from './site-links';

const defaults = {
  privacy_contact_email: CONTACT_EMAIL,
  social_instagram_url: SOCIAL_URLS.instagram,
  social_facebook_url: SOCIAL_URLS.facebook,
  social_x_url: SOCIAL_URLS.x,
};

export const getPublicContact = cache(async () => {
  const base = (process.env.NEXT_PUBLIC_BACKEND_URL || 'https://api.bookalook.in').replace(/\/$/, '');
  try {
    const response = await fetch(`${base}/api/public/contact-details`, {
      next: { revalidate: 60 },
      signal: AbortSignal.timeout(4000),
    });
    if (!response.ok) return defaults;
    const settings = await response.json() as Partial<typeof defaults>;
    return { ...defaults, ...settings };
  } catch {
    return defaults;
  }
});
