# [NEOSidekick - Write, edit and optimize Neos pages with AI](https://neosidekick.com/)

*AI agents in Neos, with workspaces, content dimensions, permissions and review built in. 
Work with [Neos 8](https://github.com/NEOSidekick/NEOSidekick.AiAssistant/tree/3.x) and [Neos 9](https://github.com/NEOSidekick/NEOSidekick.AiAssistant/tree/4.x), and popular packages like Zebra and LostInTranslation.*

Describe the page you need. NEOSidekick drafts it in your Neos workspace, finds a photo in your
media library and writes the SEO title. Then you open Workspace Review, see what changed and
choose what goes live.

![The NEOSidekick agent adds a heading and introduction directly to a page in the Neos editor.](https://neosidekick.com/_Resources/Persistent/6/c/8/0/6c80402d92cfc6800f41b7b6eaa6064b16c4b2c0/NEOSidekick%20Redaktionssystem-Agent-Teaser.gif)

*Watch the agent add content directly to a page in Neos.* [Watch the full demo in German](https://www.youtube.com/watch?v=w-yGlYy26y0)

## Contents

- [Features](#features)
  - [Create and edit content directly in Neos 9](#create-and-edit-content-directly-in-neos-9)
  - [Pick up a conversation and choose a model](#pick-up-a-conversation-and-choose-a-model)
  - [Review the draft before it goes live](#review-the-draft-before-it-goes-live)
  - [Work across content dimensions](#work-across-content-dimensions)
  - [Brief the assistant about your website](#brief-the-assistant-about-your-website)
  - [Let the assistant remember your rules](#let-the-assistant-remember-your-rules)
  - [Make room for a longer draft](#make-room-for-a-longer-draft)
  - [Connect ChatGPT, Claude and other AI apps to your Neos site](#connect-chatgpt-claude-and-other-ai-apps-to-your-neos-site)
  - [ImageAltTextEditor and ImageTitleEditor](#imagealttexteditor-and-imagetitleeditor)
  - [Image Description Generator](#image-description-generator)
  - [SEO Title and Meta Description Generator](#seo-title-and-meta-description-generator)
  - [SEO Image Alternative Text Generator](#seo-image-alternative-text-generator)
  - [More features for editors and integrators](#more-features-for-editors-and-integrators)
- [Installation](#installation)
  - [Neos compatibility](#neos-compatibility)
  - [Upgrading to 4.1](#upgrading-to-41)
- [Configuration](#configuration)
  - [API Key](#api-key)
  - [Content Language](#content-language)
  - [Content repository](#content-repository)
  - [Permissions](#permissions)
  - [Multi-site installations](#multi-site-installations)
  - [Key management (signing key of this installation)](#key-management-signing-key-of-this-installation)
  - [Reverse proxy / headless setups (Zebra, Next.js)](#reverse-proxy--headless-setups-zebra-nextjs)
  - [Page-specific AI briefings](#page-specific-ai-briefings)
- [License](#license)

## Features

### Create and edit content directly in Neos 9

The agent reads the current page and its structure, searches the site and inspects existing
content before it changes anything. It can create, edit, move or delete pages and content
elements the way the Neos UI does, and it writes SEO titles and meta descriptions directly. It
finds images and files in the Neos media library or imports media from a URL. A signed,
time-limited preview lets it check how a draft renders.

The agent addresses pages and content elements by their Neos 9 node addresses, so links in the
chat keep working after a page was moved. They take you straight to a page or content element,
even one under a collapsed branch of the page tree, in the current workspace and content
dimensions.

The **Generate** button in the rich text toolbar writes its result straight into the text.

### Pick up a conversation and choose a model

Chat threads are saved, so you can return to earlier work. Attach images, PDFs, Word documents
or text files such as Markdown, CSV, HTML, XML or JSON (up to 10 MB each), or ask the agent to
search the web for current information. Tool-call previews show what the agent is doing. You can
copy a response, edit a message, regenerate an answer or follow a suggested next step.

Choose a model to suit the task: GPT 6.1 Sol (the default), Claude Sonnet 5.5, Claude Opus 5.5,
Gemini 4 Neon, Mistral Large 4 or Grok 4.7. Claude Opus and Gemini are available from the
Standard plan.

![NEOSidekick beside an example Open Day page, with a sample prompt to revise the introduction and prepare a French version.](https://github.com/user-attachments/assets/30b60297-f580-45a3-a1eb-cce385baa9bc)

### Review the draft before it goes live

The agent saves its changes in your personal workspace and never publishes. It stays within your
Neos editor permissions for moving, deleting, hiding or creating variants; a change you may not
make is refused before anything is written. It can save a page, its text and its images in one
batch. Neos 9 has no transactions, so if a batch fails after it started writing, the answer
names the pages that were already changed. After an agent edit, only the changed page reloads
and the document tree refreshes without losing your selection.

Open **Workspace Review** from the chat to see all pending edits for the selected pages and
content dimension variants. Check what changed, then publish or discard single edits or a
selection. The result is reported back to the matching action in the chat.

![Workspace Review highlights changes to text, links, formatting, and the order of content elements.](https://github.com/user-attachments/assets/22a2b9fe-2202-495f-a645-34f86a7cc2e8)

### Work across content dimensions

Open a page variant for another content dimension preset from the chat and keep the conversation
open while you switch. The agent can create a linked variant and start with a blank page or copy
the source content. Every agent call checks which content dimensions the site supports, and
changes that would touch another dimension are refused. The assistant knows the default preset
and the fallback chains of your dimensions.

The SEO batch modules send the resolved URL of each page to the generators and write in the
language of the selected preset.

### Brief the assistant about your website

Tell NEOSidekick once what your website is about, and every draft starts from it. In the
NEOSidekick settings (backend module **NEOSidekick AI-Assistant › Configuration**) you describe
the website in a site briefing, name the target audience and choose the salutation: formal,
informal, or none at all. NEOSidekick can draft the site briefing for you from your website.

Each website of your account can have its own settings, or use the account defaults. **Copy
settings from…** starts a website from the settings of another one. The settings also reach the
AI apps you [connect to your site](#connect-chatgpt-claude-and-other-ai-apps-to-your-neos-site).

![The NEOSidekick website settings with site briefing, target audience, salutation and assistant notes.](docs%2FWebsite-Settings.png)

### Let the assistant remember your rules

Say "from now on…" or "always…" in the chat, and the agent saves the rule as an assistant note,
for example a product name it must always spell a certain way. Notes apply to every editor of the
website, and the chat shows when a note is saved, changed or removed. You find all notes in the
website settings, where you can edit or delete them. Only what an editor writes in the chat can
change notes; text on a page or in an attached document cannot.

### Make room for a longer draft

Drag the sidebar edge to widen the chat. It snaps to several widths, including half the window;
drag farther for full screen or pull it back to collapse it. The width is kept across reloads, a
double-click resets it, and the edge can also be moved with the keyboard. Neos dialogs stay
usable beside the open sidebar.

![The chat sidebar expands from a narrow column to half the Neos window.](https://github.com/user-attachments/assets/f3f7d62e-347a-402e-b91d-091e0b7bf409)

### Connect ChatGPT, Claude and other AI apps to your Neos site

Open **Connect AI apps** in the NEOSidekick settings of your site. The setup guide walks you
through ChatGPT, Claude, Claude Code and Codex, and gives you the address for any other app that
supports the Model Context Protocol (MCP). Sign in to Neos and approve the connection; then ask
the app to find content or draft a page in your Neos workspace. Like the built-in chat, connected
apps act with your Neos permissions and only prepare changes in your personal workspace; you
review and publish them in Neos.

**Connected apps** lists the apps you authorized and lets you disconnect each one. Authorization
expires after 30 days without use or after 90 days in total.

### ImageAltTextEditor and ImageTitleEditor

With a few simple YAML configurations, you can configure NodeType properties for image alternative text and image titles. In addition to AI generation, it also offers the option to configure classic fallbacks:

- If no text is set, use the title or description of the asset
- If that is not set, use the file name

This allows you to easily implement the same behavior in the editor and frontend. And my personal favorite: every time the image changes or is set, it automatically generates new text.

![Image-AltText-Editor.gif](docs%2FImage-AltText-Editor.gif)

[Read the docs](https://neosidekick.com/en/developer-guide/image-description-generator)

### Image Description Generator

With this tool, you can create image descriptions for the media browser and save them in the title or description field of the media asses. These help you better search for images in the media browser
and can be used as fallback alternative text for an image. They are optimized as image alternative texts for SEO and accessibility.

[Read the tutorial](https://neosidekick.com/en/product/features/image-description-generator) on how create dozens of image descriptions in no time, and use them as image fallback alternative texts.

![Alternate-Image-Text-Generator.png](docs%2FAlternate-Image-Text-Generator.png)

### SEO Title and Meta Description Generator

We have designed a two-step process to help you create great SEO titles and meta descriptions, that are both search engine friendly and engaging for your readers.
We designed a special backend module just to ease the to make it fast and efficient.

In the first step, we look at the pages and suggest a likely focus keyword for this page.

![Focus-Keyword-Generator.gif](docs%2FFocus-Keyword-Generator.gif)

Next we create SEO titles and meta description optimized for the given focus keyword.

![SEO-Title-and-Meta-Description-Generator.gif](docs%2FSEO-Title-and-Meta-Description-Generator.gif)

### SEO Image Alternative Text Generator

Images boost user engagement, but search engines can't interpret visuals—they rely on alt text. 

The [Image Description Generator](#image-description-generator) helps you create effective descriptions for your media. This improves the searchability of extensive media libraries and by serving as a [fallback alternative text for images](https://neosidekick.com/en/product/features/image-description-generator) it makes your site more accessible. To craft SEO-optimized alt texts, it's crucial to understand the page content and context. The same image can need different descriptions depending on how it's used. Since Neos NodeTypes do not automatically link image attributes to alt text properties, you must [configure these details for NEOSidekick in YAML](https://neosidekick.com/produkt/features/property-text-generieren#alt-tags). After this setup, you can generate SEO-friendly alt texts directly in the Neos content editor. Here, you can also systematically apply these alt texts on bulk.

NEOSidekick can identify the most relevant pages for you and provide suggestions for each image title and alternative text of these pages.

![SEO-Image-Alternative-Text-Generator.gif](docs%2FSEO-Image-Alternative-Text-Generator.gif)

### More features for editors and integrators

- **SEO fields in the inspector:** the `Neos.Seo` fields for the title override and the meta
  description get a button that generates text for the page's focus keyword.
- **Page briefing fields:** `Mixin.AiPageBriefing` adds a focus keyword (with an AI suggestion),
  a target audience and a page briefing of up to 450 characters each. Point
  `options.sidekick.focusKeyword`, `targetAudience` or `pageBriefing` at your own properties to
  use those instead.
- **Inspector editors with AI:** `MagicTextFieldEditor`, `MagicTextAreaEditor` and
  `FocusKeywordEditor` generate text for any property. Their `editorOptions` (`module`,
  `arguments`, `placeholder`) accept `SidekickClientEval:` expressions with `node`, `parentNode`,
  `documentTitle`, `documentContent`, `AssetUri`, `AssetTitle` and `AssetCaption`.
- **Image editor options:** `ImageAltTextEditor` and `ImageTitleEditor` take `imagePropertyName`,
  `fallbackAssetPropertyName`, `fallbackToCleanedFilenameIfNothingIsSet` and
  `autoGenerateIfImageChanged`.
- **Same fallback in the frontend:** the Eel helpers `NEOSidekick.getImageAltText(node, 'property')`
  and `NEOSidekick.getImageTitle(node, 'property')` return the text with the same fallbacks as the
  editor.
- **Generate inline text:** `options.sidekick.module` and `arguments` on an inline-editable
  property add a generate button to the rich text toolbar; `options.sidekick.onCreate`, a
  condition, generates the text when a matching content element is created.

## Installation

`NEOSidekick.AiAssistant` is available via Packagist. The `4.x` line is for Neos 9.0 and 9.1 and
requires PHP `^8.3`, Neos SEO `^4.2`,
[Workspace Review](https://github.com/NEOSidekick/NEOSidekick.WorkspaceReview) `^2.4.0` and
Flowpack NodeTemplates `^3.0`. Run:

```bash
composer require neosidekick/ai-assistant:"^4.1" -W
```

Then run the database migrations, which add storage for this installation's
[signing key](#key-management-signing-key-of-this-installation) and the renewable authorizations
of connected apps (MySQL, MariaDB and PostgreSQL):

```bash
./flow doctrine:migrate
```

We use semantic versioning, so every breaking change will increase the major version number.

### Neos compatibility

| Plugin version | Neos    |
|----------------|---------|
| 2.x            | 8.3     |
| 3.x            | 8.3/8.4 |
| 4.x            | 9.0/9.1 |

Sites on Neos 8.3 or 8.4 stay on the [`3.x` line](https://github.com/NEOSidekick/NEOSidekick.AiAssistant/tree/3.x).

### Upgrading to 4.1

- **No language dimension?** Set [`defaultLanguage`](#content-language) to your content's
  language *before* upgrading. It defaults to English.
- **Coming from Neos 8?** Move per-dimension-value options such as Sitegeist.LostInTranslation's
  `translationStrategy` with your dimension configuration into the content repository registry
  (see [Content repository](#content-repository)).
- **Headless or reverse-proxy setup?** Forward `/neosidekick/` to Neos and make the public host
  known (see [Reverse proxy / headless setups](#reverse-proxy--headless-setups-zebra-nextjs)).
- **Tone of voice:** the "Change tone" control and the writing style setting per website are
  gone, and the `writingStyle` NodeType option is deprecated. Describe the tone in your prompt or
  in `customPrompt`.
- **"AI" button removed:** the "AI" button and its "Edit with AI" modal are gone
  (see [below](#removed-the-ai-button-and-the-edit-with-ai-modal)).

## Configuration

No configuration beyond this README is needed on Neos 9: the plugin adapts to your content
dimensions and site configuration automatically.

### API Key

Try NEOSidekick free for 14 days, then [choose a plan](https://www.neosidekick.com/en/pricing).
To configure your license key, add the following to your Settings.yaml:

```yaml
NEOSidekick:
  AiAssistant:
    apikey: 'your-api-key-here'
```

### Content Language

If you're using content dimensions in your Neos setup, we will retrieve the content language 
from the currently active content dimension. However, if you are not using this feature of Neos, 
you need to define the default content language in the configuration, like this:

```yaml
NEOSidekick:
  AiAssistant:
    defaultLanguage: 'en'
```

`defaultLanguage` is used for every node that carries no language dimension value, i.e. on
installations without a language dimension. English (`en`) is configured out of the box.

> **Before you upgrade:** the generation language of a node without any language dimension value
> used to be hardcoded to German (`de`), ignoring `defaultLanguage`. It now follows
> `defaultLanguage`, which ships as `en`. If you do not use a language dimension, set
> `defaultLanguage` to your content's language *before* upgrading — otherwise generation silently
> switches to English.

Supported languages are:

* Danish `da`
* Danish (Denmark) `da_DK`
* Dutch `nl`
* Dutch (Netherlands) `nl_NL`
* Dutch (Belgium) `nl_BE`
* English `en`
* English (US) `en_US`
* English (Australia) `en_AU`
* English (UK) `en_UK`
* French `fr`
* French (Belgium) `fr_BE`
* French (Switzerland) `fr_CH`
* French (France) `fr_FR`
* French (Canada) `fr_CA`
* German `de`
* German (Austria) `de_AT`
* German (Germany) `de_DE`
* German (Switzerland) `de_CH`
* Italian `it`
* Italian (Italy) `it_IT`
* Italian (Switzerland) `it_CH`
* Polish `pl`
* Polish (Poland) `pl_PL`
* Spanish `es`
* Spanish (Spain) `es_ES`
* Spanish (Mexico) `es_MX`
* Spanish (Argentina) `es_AR`

### Content repository

The plugin operates on a single content repository, `default` by default. If your document nodes
live in a different one, set:

```yaml
NEOSidekick:
  AiAssistant:
    contentRepositoryId: 'default'
```

When you upgrade a site from Neos 8, per-dimension-value options like Sitegeist.LostInTranslation's
`translationStrategy` must move with your dimension configuration into the content repository
registry, e.g.:

```yaml
Neos:
  ContentRepositoryRegistry:
    contentRepositories:
      default:
        contentDimensions:
          language:
            values:
              en:
                options:
                  translationStrategy: 'sync'
```

### Permissions

By default, every editor can use the assistant.
However, if you want to restrict the access to certain roles,
you can copy this configuration into your site package.
It will give you an additional role `AiAssistantEditor`.

```yaml
roles:
  'Neos.Neos:AbstractEditor':
    privileges:
      - privilegeTarget: NEOSidekick.AiAssistant:CanUse
        permission: ABSTAIN

  'NEOSidekick.AiAssistant:AiAssistantEditor':
    description: Grants access to the NEOSidekick AiAssistant sidebar
    privileges:
      - privilegeTarget: NEOSidekick.AiAssistant:CanUse
        permission: GRANT

  'Neos.Neos:Administrator':
    privileges:
      - privilegeTarget: NEOSidekick.AiAssistant:CanUse
        permission: GRANT
```

Of course, you can also define the privilege for any
other role that you are using for example `Neos.Neos:Administrator`.

Within the assistant, the agent and connected AI apps act with the Neos permissions of the editor
who uses them. The privilege target `NEOSidekick.AiAssistant:ManageSigningKey` grants access to
the [Key management](#key-management-signing-key-of-this-installation) module and is given to
administrators by default.

The Agent API the assistant works through is documented in the
[Internal API reference](README_Internal_API.md).

### Multi-site installations

The page list the assistant works with belongs to one Neos site. When the assistant names a
site, that site is used; otherwise the site whose active Domain record matches the host the
request came in on (the same suffix matching the frontend routing uses, and regardless of
whether the site is online); if no record matches, Neos's default site is used (the one
configured as `Neos.Neos.defaultSiteNodeName`, else the first online site). Only when Neos
has no default site either does the first site below the sites root step in, and that
fallback is logged. Every answer lists the site node names of the installation, so
the assistant can ask for another site by name; naming a site that does not exist is refused
with a `400` listing the available names.

### Key management (signing key of this installation)

This installation identifies itself to NEOSidekick with an RSA key pair, stored in one row of
`neosidekick_aiassistant_domain_model_agentsigningkeyrecord` and generated automatically the
first time an editor authorizes the assistant. **A database dump contains the private key**:
treat dumps as secret and replace the key after handing one out.

The **Key management** module (administrators only, privilege target
`NEOSidekick.AiAssistant:ManageSigningKey`) re-sends the key and this installation's host set on every
load and shows the fitting remedy. When the address is unknown it asks which of three applies:
*same installation, new web address* (add a Domain record, then reload on an already registered
address; no key change), *this is a copy* (own key, the original keeps working, tools connected
here must be reconnected; when the copied original key can still sign, website settings and
assistant notes are carried over when a site is first used here, otherwise the copy starts
without them), or *we moved the site* (irreversible, confirmed in a dialog that names the
consequence: the old domain is disconnected and its editors lose the assistant; website settings
and assistant notes move along).

Shell: `./flow agentkey:show`, `agentkey:push`, `agentkey:generate --force` (`--relabel` is the
"we moved the site" equivalent). Re-enrolment fallback: delete the row, then `agentkey:generate`.

### Reverse proxy / headless setups (Zebra, Next.js)

If you run Neos headless behind a frontend proxy — for example a
[Zebra](https://github.com/networkteam/zebra) Next.js frontend that renders the site
and proxies backend requests to Neos — the proxy **must forward the `/neosidekick/`
URL prefix** to the Neos backend. All of this package's routes live under that prefix:

- `/neosidekick/api/*` — the internal Agent API consumed by the NEOSidekick platform
- `/neosidekick/agent/*` — the agent authorization flow (chat sidebar consent)
- `/neosidekick/aiassistant/*` — the backend UI service

If the proxy only forwards `/neos/` (and assets), every `/neosidekick/*` request is
served by the frontend instead of Neos and returns the frontend's own 404, so the
Agent API and the chat authorization silently break.

With Next.js this means adding the prefix to your `middleware.ts` matcher, next to the
existing `/neos/` entry, for example:

```ts
export const config = {
    matcher: [
        '/neos/:path*',
        '/neosidekick/:path*', // forward the AiAssistant routes to Neos
        // …your other proxied paths (assets, etc.)
    ],
};
```

**Public host / trusted proxies.** The plugin reports the site's public domain to the
NEOSidekick platform so the authorization popup and platform callbacks target the
correct URL. It first uses the matching Neos `Domain` record for the request; if none
matches it falls back to the active request's base URI. For that fallback to yield the
public host (and not the internal upstream host the proxy connects to), configure
Flow's [trusted proxies](https://flowframework.readthedocs.io/en/stable/TheDefinitiveGuide/PartV/Http.html#trusted-proxies)
so the forwarded `Host`/`Proto` headers are honoured, **or** add a Neos `Domain`
record for each public host you serve the backend on.

### Page-specific AI briefings

By default, we add the mixin `NEOSidekick.AiAssistant:Mixin.AiPageBriefing` to the Neos.Neos:Document NodeType to allow editors to fine-tune the NEOSidekick AI Assistant behavior. 
Advanced users can also build their own based on the [NEOSidekick YAML API](https://neosidekick.com/en/product/features/build-your-own-ai#page-specific-briefings).

![AiPageBriefing.png](docs%2FAiPageBriefing.png)

#### Deprecated: `writingStyle` in a node type's `options.sidekick.arguments`

The argument `writingStyle` (for example `writingStyle: 'tech_advocate'`) still works, but it is deprecated and will be removed in a future release. Describe the tone in the prompt instead, for example in `customPrompt`. The writing style setting per website has already been removed.

#### Removed: the "AI" button and the "Edit with AI" modal

4.x no longer has the "AI" button in the node toolbar and in the rich text toolbar, nor the "Edit with AI" modal it opened. Editors ask the assistant in the sidebar instead. You can remove the editor option `sidekickModifyButton` from your node types and the setting `NEOSidekick.AiAssistant.modifyTextModal` from your configuration; the settings schema no longer knows it.

# License

This package is licensed under the GNU General Public License v3.0 or later, see [LICENSE](LICENSE). The AI features use the NEOSidekick service, which needs an API key from one of our [free or paid plans](https://neosidekick.com/preise). For feature wishes, write to [support@neosidekick.com](mailto:support@neosidekick.com).
