import type { Metadata } from 'next';
import LegalDocumentView from '@/components/LegalDocumentView';
import { PRIVACY_POLICY } from '@/lib/legal';
import { CONTACT_EMAIL } from '@/lib/site-links';
import { getPublicContact } from '@/lib/public-contact';

export const metadata: Metadata = {
  title: 'Privacy Policy',
  description: PRIVACY_POLICY.summary,
};

export default async function PrivacyPage() {
  const contact = await getPublicContact();
  const sections = PRIVACY_POLICY.sections.map((section) => ({
    ...section,
    blocks: section.blocks.map((block) => ({
      ...block,
      text: block.text?.replaceAll(CONTACT_EMAIL, () => contact.privacy_contact_email),
    })),
  }));
  return <LegalDocumentView doc={{ ...PRIVACY_POLICY, sections }} />;
}
