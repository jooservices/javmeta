# WhatsApp channel: costs and template approval

Status: **not started**. The owner deferred the WhatsApp channel on 2026-11-11. JOOXCR-219 forbids writing the adapter before the owner has
read this page and decided to proceed and to pay for a WhatsApp Business account. Telegram stays the only notification channel until then.

This page records what Meta publishes about the WhatsApp Business Platform (Cloud API), read from Meta's own documentation on 2026-11-28. Meta
changes prices and rules often and some of its pages carry old dates, so **check the live pages linked below before deciding**. No rate card is
copied here on purpose: a copied price would be out of date.

## What the channel would do

Send the same notifications as Telegram and answer the same questions through the same handlers (JOOXCR-701 and JOOXCR-702). Both are blocked
on the decision at the end of this page.

## Costs

- Meta bills **per delivered message**, not per message sent. A message from the business to a user has exactly one category and so costs at
  most one charge. For marketing, utility, authentication and service messages the price depends on the category and on the **country calling
  code of the recipient**. **Meta Business Agent** is the exception: it is billed by tokens at a global rate (the pricing page gives USD 2.00 per
  million tokens), not by recipient country.
  ([Pricing](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing))
- The categories on that page are marketing, utility, authentication, service and, since 2026-07-01, Meta Business Agent. Meta's
  business.whatsapp.com pricing page lists fewer, so the developer documentation is the one to follow.
- Utility and authentication prices come in volume tiers. Marketing prices are fixed per rate card for the Cloud API.
- **Service messages** (a reply inside the 24-hour customer service window opened by the user) were free from November 2024. The pricing page
  says each business phone number gets **1,000 free service messages a month**, which do not carry over, and that charging starts with the
  1,001st. The page [non-template messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/non-template-messages)
  announces that service messages, and utility templates sent inside an open window, become billable on 2026-10-01. The two pages do not agree on
  whether that change is already in force, and the date has passed, so **read the live pricing page to see what applies now**.
- **Utility templates do not share the service allowance.** A utility template sent outside a customer service window is billable.
- The rate card is a table by recipient country calling code and category. It is not reproduced here.

What it would cost XCrawler is **not known** from the documentation alone: it depends on the category Meta assigns to each template, on the
number of recipients and their countries, and on how many messages a day the alerts produce. The measured number of alerts a day can be taken
from `alert_events`; it has not been put against a rate card here.

## Template approval

A message that starts a conversation, outside the 24-hour customer service window, must use a **template** that Meta has approved.
([Template fundamentals](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/overview))

- Every template carries a category, marketing, utility or authentication. Meta checks the category against the content. Since 2025-04-09 a
  template submitted as utility that Meta judges to be marketing is approved as marketing and billed as marketing.
  ([Template categorization](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/template-categorization.md))
- A template is reviewed automatically when it is created or edited, with manual review where needed, and the review can take up to 24 hours.
  Common rejection reasons are parameter formatting (a template that starts or ends with a parameter) and content that breaks policy.
  ([Template review](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/template-review/))
- Only an `APPROVED` template can be sent. The status is read from the template API or from the `message_template_status_update` webhook. A
  rejected template, or one in any other status, cannot be sent.
- Only templates in `APPROVED`, `REJECTED` or `PAUSED` status can be edited, and the category of an approved template cannot be changed.
  ([Template management](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/template-management/))

For XCrawler this means every alert text (the registry in `App\Services\Notifications\NotificationRegistry`) would need an approved template
with fixed parameters before it could be sent outside a customer service window, and a change of wording is a new review of up to a day.

## What the owner has to decide

1. Whether to start the WhatsApp channel and to pay for a WhatsApp Business account (a Meta business account, a verified phone number and a
   payment method). The proposed default in the ticket is **not to start**.
2. If yes, who may receive messages, and whether alerts may be sent as templates outside the customer service window.

Until the owner records the decision on JOOXCR-219, no adapter, setting or webhook is added.
