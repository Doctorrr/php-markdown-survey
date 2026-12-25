---
title: MarkSurvey demo: every field type
description: A sample survey that shows every field type.
minutes: 3
---

# @welcome

![A Markdown file turns into an accessible web form](demo.png)

This page is a **plain Markdown file**. It shows every field type MarkSurvey supports; see the [format guide](https://github.com/Doctorrr/php-markdown-survey/blob/main/docs/FORMAT.md).

- Answers are saved as you go.
- You can switch the language without losing them.

## About you

Short answers are fine.

- [text*] name | Your name | As you would like to be addressed
- [email*] email | Email | We use it only to reply to this survey
- [tel] phone | Phone | With the country code

## Your company

- [url*] site | Main website | A link or a social media name
- [urls] links | Other links | One link per field
- [number:1-100000] employees | Number of employees | From 1 to 100000
- [select*] offer | What do you sell? | Choose the main one
  - products: Products
  - services: Services
  - both: Both
- [radio] format | How do you work with customers?
  - online: Online
  - offline: In person
  - mixed: Both ways
- [checkboxes] channels | How do customers find you? | Choose all that apply
  - search: Search engines
  - ads: Advertising
  - referral: Referrals
  - social: Social media
- [checkbox] suppliers | We are looking for suppliers now

## Your opinion

- [scale:1-5*] difficulty | How hard is it to find new customers? | 1 is easy, 5 is very hard
- [textarea] pain | What is the hardest part? | Up to 1500 characters

## Consent

- [consent] consent | I agree to the processing of my data. Replace this text and link to your own PDF: `[policy](privacy.pdf)`
- [consent_invite] consent_invite | Send me an invitation when the service launches

# @thanks

Your answers have been saved. This text supports **Markdown** and [links](https://github.com/Doctorrr/php-markdown-survey).

You can come back in this browser and change your answers.

# @agent-prompt

Fill in the survey on this page using the tool "fill_survey".
Use only facts about me and my company that you already know or that I confirm. Ask me about anything missing.
Do not guess, do not tick consent boxes and do not submit the form: I will check and submit it myself.
