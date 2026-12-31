---
title: Platform Settings (Landlord)
route: landlord_settings, landlord_plan, landlord_agent, landlord_api_key, landlord_blog
scope: landlord
roles: ROLE_SUPER_ADMIN
summary: Platform-wide switches, Paystack and email credentials, plans, agents, API keys and the blog.
---

# Platform Settings (Landlord)

Open **Platform → Settings**.

## Online payments (platform-wide)

One switch stops online collection for **every** school at once — for a provider outage or suspension. Each school keeps its own setting and returns to it when you switch the platform back on.

This is separate from the per-school switch on **Schools → Edit → Payments**.

## Paystack credentials

**Settings → Payments** holds the Paystack secret and public keys (encrypted at rest, write-only display). A key pasted here takes effect on the next payment without a deploy. Clearing the key falls back to the environment, then to transfers only.

## Email / SMTP

**Settings → Email** holds the SMTP settings used for invoices, receipts and reminder mail, with a test button.

## Plans

**Plans** manages the pricing catalogue — flat, per-student and licence plans, public visibility and enterprise terms.

## Agents

**Agents** manages reseller/partner accounts. An agent has their own portal and can register schools; **Referred by** on a school's edit page records the agent.

## Blog & API keys

- **Blog** — write and publish public articles at `/blog`.
- **API keys** — machine access to the public blog API (`/api/v1/blog`).
