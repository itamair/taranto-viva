# Agent Ready

Makes Taranto-Viva.com easy to discover and read for AI agents.

## Features

- **JSON-LD structured data** on every front-end page: `Organization` (with
  `sameAs`, `ContactPoint`, founder and area served), `WebSite` (with a
  `SearchAction`), `WebPage`/`CollectionPage`, a `Map` on the front page, and a
  main entity per content type (`Place`, `Event`, `Article`, `Photograph`,
  `Report`, with coordinates and dates taken from geofield and date fields).
- **`/llms.txt`**: a Markdown summary of the site with its key pages, data
  endpoints and contact details.
- **Markdown negotiation**: any HTML page is returned as Markdown when the
  request prefers `Accept: text/markdown`. The conversion happens in an HTTP
  middleware that wraps the page cache, so only the HTML variant is cached by
  Drupal; both variants send `Vary: Accept`.
- **RFC 8288 `Link` headers** on HTML pages, pointing at the Markdown
  alternate, `/llms.txt`, the MCP Server Card and the sitemap.
- **MCP Server Card** at `/.well-known/mcp/server-card.json` and an AI Catalog
  at `/.well-known/ai-catalog.json`, both describing the MCP endpoint provided
  by the contrib `mcp` module.
- **WebMCP tools** registered on page load (`search_site`, `find_places`,
  `get_page_markdown`) and a declarative tool on the search block form.

## Configuration

Settings are at *Configuration > Web services > Agent Ready*
(`/admin/config/services/agent-ready`). The key pages and data endpoints listed
in `llms.txt`, and the schema.org type of each content type, are stored in
`agent_ready.settings` and can be changed with `drush config:edit`.

The Markdown conversion uses `league/html-to-markdown` (required in the root
`composer.json`) and falls back to plain text when the library is missing.
