---
title: 'External Features'
description: 'Catalog of external, community, and official add-on features available via Composer for StaticForge.'
template: docs
menu: '3.2'
og_image: "Bridge connecting two digital islands, plug connecting into a socket, data integration, seamless connection, glowing energy flow, --ar 16:9"
---
# External Features

While StaticForge comes with a robust set of built-in features, its true power lies in its extensibility. The community and the core team maintain a collection of external features that can be installed via Composer to add specialized functionality to your site.

These features are not included in the core installation to keep the base lightweight, but they can be easily added to any project.

## Available Packages

### **[Chapter Navigation](https://github.com/calevans/staticforge-chapternav)**
(`calevans/staticforge-chapternav`)<br />
Automatically generates sequential prev/next navigation links for documentation pages based on menu ordering.<br /><br />
### **[Gallery](https://github.com/calevans/staticforge-gallery)**
(`calevans/staticforge-gallery`)<br />
Adds a `[gallery]` shortcode for building responsive image galleries from a content-relative directory of images, with bundled CSS/JS assets copied into your build automatically.<br /><br />
### **[Google Analytics](https://github.com/calevans/staticforge-google-analytics)**
(`calevans/staticforge-google-analytics`)<br />
Adds Google Analytics tracking code to your site.<br /><br />
### **[Podcast Feature](https://github.com/calevans/staticforge-podcast)**
(`calevans/staticforge-podcast`)<br />
Adds full podcasting support to StaticForge. It extends the RSS Feed feature to support iTunes/Apple Podcast tags, manages media file enclosures, and includes tools for inspecting media files.<br /><br />
### **[Popup Feature](https://github.com/calevans/staticforge-popup)**
(`calevans/staticforge-popup`)<br />
Adds support for popups on your site.<br /><br />
### **[S3 Media Offload](https://github.com/calevans/StaticForgeS3)**
(`calevans/staticforge-s3`)<br />
Keeps the media you choose by file extension, such as `mp3` and `mp4` files or `jpg` and `png` images, in an AWS S3 bucket (or an S3-compatible service) instead of in your repository and on your web server. Pages, feeds and frontmatter keep their normal local paths in your content, and every build renders them as S3 or CDN URLs, including links inside JSON-LD and markup that other features add, such as a popup. Adds `media:upload`, `media:download`, `media:status` and `media:prune` commands, records what it uploaded in a `s3-media.json` file you commit, and offloads automatically during `site:upload`. Works with the Podcast Feature and the Gallery when a site uses them, and needs neither. Galleries need Gallery 3.1 or later to list offloaded images.<br /><br />
### **[Site Downloader](https://github.com/calevans/staticforge-sitedownloader)**
(`calevans/staticforge-sitedownloader`)<br />
Adds a `site:download` command that crawls an existing live website and converts its pages into Markdown content files, downloading linked assets and rewriting internal links along the way — useful for migrating an existing site into StaticForge.<br /><br />
### **[Social Metadata](https://github.com/calevans/staticforge-social-metadata)**
(`calevans/staticforge-social-metadata`)<br />
Automatically generates Open Graph and Twitter Card metadata tags for your pages. It supports site-wide defaults and per-page overrides via frontmatter to ensure your content looks great when shared on social media.<br /><br />
### **[Answer Engine Optimization](https://github.com/calevans/staticforge-answer-engine-optimization)**
(`calevans/answer-engine-optimization`)<br />
Prepares your site for AI-powered search engines and LLM agents (ChatGPT, Perplexity, Claude, Gemini). It automatically injects JSON-LD structured data (Article and FAQPage schemas), generates an `/llms.txt` AI sitemap, publishes clean `.md` mirrors of your Markdown pages for machine consumption, and adds AI-crawler-friendly rules to your `robots.txt`. FAQ schema can be defined in frontmatter or via the `[aeo_faq]` shortcode.<br /><br />

## Installing External Features

To install an external feature, follow these steps:

1.  **Install via Composer:**
    Run the following command in your project root:
    ```bash
    composer require vendor/package-name
    ```

2.  **Run Setup Command:**
    Most external features come with example configuration files. Run the setup command to copy them to your project root:
    ```bash
    php bin/staticforge.php feature:setup vendor/package-name
    ```
    This will create example files like `.env.example.package-name` or `siteconfig.yaml.example.package-name`.

3.  **Configure:**
    Review the generated example files and add the necessary configuration settings to your main `.env` file or `siteconfig.yaml`.

Once installed and configured, StaticForge will automatically discover and load the feature.
