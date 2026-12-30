<?php

namespace App\Support;

/**
 * Builds the Knowledge Base for one signed-in user.
 *
 * The sidebar is the single source of truth for what a user may open, so a topic is listed only
 * when its screen is in that user's sidebar, and plan-only features are listed only when the
 * studio's running plan includes them.
 */
final class KnowledgeBase
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $navGroups  the user's sidebar groups from UiCatalogue
     * @param  object|null  $plan  the studio's running plan version, or null when no plan is running
     * @return array{guides: list<array{title: string, intro: string, topics: list<array{title: string, text: string, href: string}>}>, faqs: list<array{question: string, answer: string}>}
     */
    public static function for(array $navGroups, ?object $plan): array
    {
        $screens = [];
        foreach ($navGroups as $items) {
            foreach ($items as $item) {
                $screens[mb_strtolower(trim((string) ($item['label'] ?? '')))] = (string) ($item['href'] ?? '');
            }
        }
        $has = static fn (string $flag): bool => $plan !== null && (bool) ($plan->{$flag} ?? false);
        $webLink = $plan !== null && ! (bool) ($plan->boq_pdf_only ?? false);

        $guides = [];
        foreach (self::guides($has, $webLink) as $guide) {
            $topics = [];
            foreach ($guide['topics'] as $topic) {
                $key = mb_strtolower($topic['screen']);
                if (! isset($screens[$key]) || ! ($topic['when'] ?? true)) {
                    continue;
                }
                $topics[] = ['title' => $topic['screen'], 'text' => $topic['text'], 'href' => $screens[$key]];
            }
            if ($topics !== []) {
                $guides[] = ['title' => $guide['title'], 'intro' => $guide['intro'], 'topics' => $topics];
            }
        }

        $faqs = [];
        foreach (self::faqs($webLink) as $faq) {
            if (isset($screens[mb_strtolower($faq['screen'])]) && ($faq['when'] ?? true)) {
                $faqs[] = ['question' => $faq['question'], 'answer' => $faq['answer']];
            }
        }

        return ['guides' => $guides, 'faqs' => $faqs];
    }

    /**
     * @param  callable(string): bool  $has
     * @return list<array{title: string, intro: string, topics: list<array{screen: string, text: string, when?: bool}>}>
     */
    private static function guides(callable $has, bool $webLink): array
    {
        $channels = array_keys(array_filter([
            'Meta lead forms' => $has('meta_integration'),
            'Google lead forms' => $has('google_integration'),
            'WhatsApp' => $has('personal_whatsapp') || $has('whatsapp_business_api'),
            'conversion tracking' => $has('conversion_api'),
        ]));

        // The guides carry the same names and order as the sidebar, so a screen is easy to find.
        return [
            [
                'title' => 'CRM & Leads',
                'intro' => 'From a new enquiry to the next follow-up.',
                'topics' => [
                    ['screen' => 'Dashboard', 'text' => 'Your starting screen. It shows enquiries, quotation approvals and confirmed client projects at a glance.'],
                    ['screen' => 'Today’s Work', 'text' => 'Everything due today in one list. Start your day here and work from the top.'],
                    ['screen' => 'Leads', 'text' => 'Add a lead, open it and click Call to save the call outcome. Notes, status changes and questionnaire answers stay on the lead.'],
                    ['screen' => 'My Leads', 'text' => 'The leads assigned to you. Open a lead and click Call to save the call outcome and set the next follow-up.'],
                    ['screen' => 'Worked Leads', 'text' => 'A record of the calls and conversation notes already saved, so you can see what was last said to a client.'],
                    ['screen' => 'Follow-ups & Tasks', 'text' => 'All scheduled follow-ups and site visits. Finish a task or move it to a new date from here.'],
                    ['screen' => 'Site Visits', 'when' => $has('site_visit'), 'text' => 'Schedule or reschedule a visit for a lead, then add the site photos and floor-plan PDFs after the visit.'],
                    ['screen' => 'Archive', 'text' => 'Leads taken out of the active list are kept here, so nothing is lost.'],
                ],
            ],
            [
                'title' => 'Clients & Projects',
                'intro' => 'What happens after the client says yes.',
                'topics' => [
                    ['screen' => 'Clients', 'text' => 'Confirmed clients appear here after a final quotation is converted, with their projects and private documents.'],
                    ['screen' => 'Projects', 'text' => 'Each confirmed project stays linked to the quotation it came from.'],
                ],
            ],
            [
                'title' => 'Costing & BOQ',
                'intro' => 'Prepare the scope once, then send it as a quotation.',
                'topics' => [
                    ['screen' => 'Categories & subcategories', 'text' => 'Set up your work categories and subcategories first. BOQ items are grouped by them.'],
                    ['screen' => 'Rate Catalogue', 'text' => 'Save your material and labour rates once and reuse them in any room.'],
                    ['screen' => 'BOQ Templates', 'text' => 'Keep ready-made rooms and full-home presets. Applying a template copies its rooms and items into the client BOQ.'],
                    ['screen' => 'BOQ Builder', 'text' => 'Pick a lead, add rooms or apply a template, adjust quantities and rates, then prepare the quotation. The BOQ Lead gives each BOQ request to a BOQ Maker.'],
                    ['screen' => 'Quotations', 'text' => $webLink
                        ? 'Choose a proposal design and send the quotation for review. Once it is approved, download the PDF or share the client web link by email or WhatsApp. Prepare V2 or V3 when the client asks for changes, then mark the final one.'
                        : 'Choose a proposal design and send the quotation for review. Once it is approved, send the PDF by email or download it. Prepare V2 or V3 when the client asks for changes, then mark the final one.'],
                ],
            ],
            [
                'title' => 'Reports & Insights',
                'intro' => 'See how the studio is doing.',
                'topics' => [
                    ['screen' => 'Reports & Analytics', 'text' => 'Review how leads, follow-ups and conversions are moving over time.'],
                    ['screen' => 'Cost reports', 'text' => 'Compare cost across categories, rooms and quotation versions.'],
                    ['screen' => 'Activity Log', 'text' => 'A dated record of the CRM activity on leads, conversations, follow-ups and linked projects.'],
                ],
            ],
            [
                'title' => 'Lead Capture & Channels',
                'intro' => 'Bring enquiries into the CRM without typing them in.',
                'topics' => [
                    ['screen' => 'Lead Forms', 'text' => 'Create an enquiry form and share its link or place it on your website. Every submission becomes a lead.'],
                    ['screen' => 'Call Questionnaires', 'text' => 'Build a reusable list of requirement questions and send it to the client from a call.'],
                    ['screen' => 'Popup Form Designs', 'text' => 'Choose a popup design, set its colours and copy the embed snippet for your website.'],
                ],
            ],
            [
                'title' => 'Settings',
                'intro' => 'Set the studio up once.',
                'topics' => [
                    ['screen' => 'Company profile', 'text' => 'Your studio name and contact details. They are printed on the quotation header.'],
                    ['screen' => 'Workspace Defaults', 'text' => 'Defaults used for new leads, BOQs and quotations. Quotations already saved do not change.'],
                    ['screen' => 'Lead Statuses', 'text' => 'Add and manage the statuses used for your leads and your site visits.'],
                    ['screen' => 'Theme & Appearance', 'text' => 'Upload your studio logo and choose the workspace colours.'],
                    ['screen' => 'Team & Roles', 'text' => 'Invite co-workers, choose what each role may do and see the 4-digit workspace PIN.'],
                    ['screen' => 'Auto Distribution', 'text' => 'Set rules that give new leads to your team automatically, and see how many were assigned today.'],
                    ['screen' => 'My Completions', 'text' => 'Track the leads you have completed, how long each one took and any delay notes.'],
                    ['screen' => 'Integrations', 'text' => $channels !== []
                        ? 'Connect your channels so leads arrive on their own. Your plan includes: '.implode(', ', $channels).'. Email sending and form security are set here too.'
                        : 'Set up email sending and form security for your workspace here.'],
                    ['screen' => 'AI Connect', 'text' => 'Add your AI key to switch on the Aura assistant for your workspace.'],
                    ['screen' => 'Plan & Billing', 'text' => 'See your current plan and its limits, and upgrade or renew.'],
                ],
            ],
        ];
    }

    /** @return list<array{screen: string, question: string, answer: string, when?: bool}> */
    private static function faqs(bool $webLink): array
    {
        return [
            [
                'screen' => 'Quotations',
                'question' => 'How do quotation revisions (V1, V2, V3) work when a client asks for changes?',
                'answer' => 'Each lead has one working BOQ. To change a quotation that already went to the client, edit the BOQ and prepare a new version (V2). The version already sent stays with the client until V2 is approved and sent; then V2 takes its place. A sent quotation itself never changes.',
            ],
            [
                'screen' => 'Quotations',
                'question' => 'Why can I not send a quotation to the client yet?',
                'answer' => 'A quotation goes to the client only after the BOQ Lead (or the Owner or a Manager) approves it. Open the quotation and click Send for review. If it is sent back, read the remark, correct the BOQ and prepare the quotation again.',
            ],
            [
                'screen' => 'BOQ Builder',
                'question' => 'Who builds the BOQ of a lead?',
                'answer' => 'The lead’s handler marks that the client said yes and turns BOQ on, from the BOQ card on the lead page. The BOQ Lead sees every such request in BOQ Builder and gives it to a BOQ Maker. A BOQ Maker sees only the leads given to them.',
            ],
            [
                'screen' => 'Quotations',
                'when' => $webLink,
                'question' => 'How do I know whether a client opened the quotation web link?',
                'answer' => 'Every quotation has its own private client web link. Each time the client opens it, the Web link opens count and the last-opened time update on the Quotations list and on the quotation itself.',
            ],
            [
                'screen' => 'Quotations',
                'when' => ! $webLink,
                'question' => 'How do I send a quotation to the client?',
                'answer' => 'Your plan sends quotations as a PDF. Open the quotation and send the PDF by email, or download it and share it yourself.',
            ],
            [
                'screen' => 'BOQ Builder',
                'question' => 'Do I have to build every BOQ from scratch?',
                'answer' => 'No. Save your usual rooms and items in BOQ Templates, then apply a template inside the BOQ Builder. The rooms and items are copied into that client’s BOQ and you only adjust quantities and rates.',
            ],
            [
                'screen' => 'Theme & Appearance',
                'question' => 'Where does the studio logo on quotations come from?',
                'answer' => 'Upload your logo under Settings → Theme & Appearance and check your contact details under Company profile. Every proposal design uses that logo and header.',
            ],
            [
                'screen' => 'My Leads',
                'question' => 'Why can I not see all the leads in the studio?',
                'answer' => 'Your role shows only the leads assigned to you. Ask your studio admin if you need access to more.',
            ],
            [
                'screen' => 'My Leads',
                'question' => 'How does my client get a BOQ and quotation?',
                'answer' => 'Open the lead and use the BOQ card: mark how the client said yes, then turn BOQ on. The BOQ team builds the BOQ and sends the approved quotation to your client. You can read every quotation sent to your client there, and record the client’s yes (Mark final) or no.',
            ],
            [
                'screen' => 'Team & Roles',
                'question' => 'What is the workspace PIN and where do I find it?',
                'answer' => 'It is a 4-digit PIN that a co-worker enters once when signing in on a new device. The SaaS Admin issues it and it is emailed to every co-worker you add. Open Settings → Team & Roles to see it. To get a new one, contact the SaaS Admin.',
            ],
        ];
    }
}
