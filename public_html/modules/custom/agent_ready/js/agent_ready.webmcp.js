/**
 * @file
 * Registers WebMCP tools so that in-browser AI agents can use the site.
 *
 * Loaded in the document head with no dependencies, so the tools are
 * registered on page load. Supports both the current document.modelContext
 * API and the earlier navigator.modelContext one; does nothing in browsers
 * without WebMCP. Drupal settings are read lazily, when a tool runs.
 */
(() => {
  const modelContext = document.modelContext || navigator.modelContext;
  if (!modelContext || typeof modelContext.registerTool !== 'function') {
    return;
  }

  /**
   * Gets the module settings, available once drupalSettings is parsed.
   *
   * @return {object}
   *   The agentReady settings.
   */
  const getSettings = () =>
    (window.drupalSettings && window.drupalSettings.agentReady) || {};

  /**
   * Builds a same-origin URL for a site path, with the language prefix.
   *
   * @param {string} path
   *   The path, with leading slash.
   *
   * @return {URL}
   *   The URL.
   */
  const siteUrl = (path) => {
    const pathSettings = (window.drupalSettings && window.drupalSettings.path) || {};
    const basePath = pathSettings.baseUrl || '/';
    const prefix =
      pathSettings.pathPrefix ||
      (document.documentElement.lang ? `${document.documentElement.lang}/` : '');
    return new URL(
      `${basePath}${prefix}${String(path).replace(/^\/+/, '')}`,
      window.location.origin,
    );
  };

  /**
   * Converts an HTML string to plain text.
   *
   * @param {string} html
   *   The HTML.
   *
   * @return {string}
   *   The text content.
   */
  const toText = (html) =>
    new DOMParser()
      .parseFromString(html || '', 'text/html')
      .body.textContent.replace(/\s+/g, ' ')
      .trim();

  const tools = [
    {
      name: 'search_site',
      description:
        'Full-text search of Taranto-Viva.com content (places of interest, georeferenced images, events, civic reports and pages about the city of Taranto, Italy). Returns titles, URLs and snippets.',
      inputSchema: {
        type: 'object',
        properties: {
          query: {
            type: 'string',
            description: 'Keywords or phrase to search for.',
          },
        },
        required: ['query'],
      },
      annotations: { readOnlyHint: true },
      async execute({ query }) {
        const url = siteUrl(getSettings().searchPath || '/search/node');
        url.searchParams.set('keys', query);
        const html = await fetch(url).then((response) => response.text());
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const results = [
          ...doc.querySelectorAll('.search-results__item, .search-result'),
        ].map((item) => {
          const link = item.querySelector('a');
          const snippet = item.querySelector('.search-result__snippet');
          return {
            title: link ? link.textContent.trim() : '',
            url: link ? link.href : '',
            snippet: snippet ? toText(snippet.innerHTML).slice(0, 300) : '',
          };
        });
        return JSON.stringify({ query, count: results.length, results });
      },
    },
    {
      name: 'find_places',
      description:
        'Finds places of interest in and around Taranto (monuments, museums, churches, parks, military sites...) by name, category or description. Returns names, categories, coordinates and page URLs.',
      inputSchema: {
        type: 'object',
        properties: {
          query: {
            type: 'string',
            description:
              'Text to match against the place name, category and description. Leave empty to list all places.',
          },
          limit: {
            type: 'integer',
            description: 'Maximum number of places to return.',
            minimum: 1,
            maximum: 100,
            default: 20,
          },
        },
      },
      annotations: { readOnlyHint: true },
      async execute({ query = '', limit = 20 }) {
        const endpoint = getSettings().placesEndpoint || '/taranto_viva_geoplaces_geojson';
        const data = await fetch(siteUrl(endpoint)).then((response) =>
          response.json(),
        );
        const needle = query.toLowerCase();
        const places = (data.features || [])
          .map((feature) => {
            const props = feature.properties || {};
            const geometry = feature.geometry || {};
            return {
              name: props.name || '',
              subtitle: props.field_sub_title || '',
              category: props.field_category_type || '',
              description: toText(props.description).slice(0, 400),
              url: props.weblink || '',
              geometryType: geometry.type || '',
              coordinates:
                geometry.type === 'Point' ? geometry.coordinates : undefined,
            };
          })
          .filter(
            (place) =>
              !needle ||
              `${place.name} ${place.subtitle} ${place.category} ${place.description}`
                .toLowerCase()
                .includes(needle),
          )
          .slice(0, Math.max(1, Math.min(100, limit)));
        return JSON.stringify({ query, count: places.length, places });
      },
    },
    {
      name: 'get_page_markdown',
      description:
        'Returns the Markdown version of a Taranto-Viva.com page (much smaller than HTML). Use the current page when no path is given.',
      inputSchema: {
        type: 'object',
        properties: {
          path: {
            type: 'string',
            description:
              'Site path or same-site URL, for example "/en/about". Defaults to the current page.',
          },
        },
      },
      annotations: { readOnlyHint: true },
      async execute({ path } = {}) {
        const url = new URL(path || window.location.href, window.location.origin);
        if (url.origin !== window.location.origin) {
          throw new Error('Only pages of this site can be fetched.');
        }
        const response = await fetch(url, {
          headers: { Accept: 'text/markdown' },
        });
        return response.text();
      },
    },
  ];

  tools.forEach((tool) => {
    try {
      Promise.resolve(modelContext.registerTool(tool)).catch(() => {});
    } catch (e) {
      // A tool with the same name may already be registered.
    }
  });
})();
