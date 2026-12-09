# Browser-generated query vectors

Browser mode computes query embeddings in the visitor's browser for semantic and hybrid search. The default remains `query_vector_source = server`; enabling browser mode requires an index built with the compatible EmbeddingGemma 2 model and 512-dimensional vectors. Existing BGE-M3 or other embeddings are not compatible and must be reindexed before switching. Document indexing remains a separate process.

In the instance's local `embedding.ini`, set:

```ini
[Embedding]
query_vector_source = browser_only
dimension = 512
; Set browser_model, browser_revision and browser_model_id to match the installed assets
```

These settings affect browser mode only; `model` remains the server embedding model. The revision must be a lowercase 40-character commit hash; model identifiers use `organization/name` syntax.

The asset installer reads the model ID, revision and expected SHA-256 hashes from `embedding.ini`. To switch to a compatible model, set the three browser model options and update the digests under `[BrowserAssetHashes]` in your local override. Rerun the installer to verify and install the files. The worker still requires the EmbeddingGemma-compatible output shape, query prefix, Q8 precision, and 512-dimensional normalization. The indexed document vectors must be compatible as well. Changing identifiers alone cannot convert another model or index.

Configure the Solr core, vector field, similarity parser and thresholds for the existing index. The browser implementation uses Q8 precision, retrieval-query task and the prefix `task: search result | query: `. Ensure document vectors and the query model are compatible. The first 512 output components are normalized to unit length. The PHP runtime needs mbstring and intl for consistent Unicode normalization.

Prepare the same-origin runtime and model assets from the VuFind root (Python 3.11 or newer, network access required):

```sh
python3 public/browser-embeddings/prepare-assets.py public/browser-embeddings/assets
```

The script reads the local configuration when present (use --config to select another file) and verifies pinned SHA-256 hashes; serve these assets and retain them across application upgrades. The first browser visit downloads approximately 374 MB. Browser storage, WebAssembly SIMD, and a compatible browser are needed; WebGPU is used when available. Configure the site's content security policy to permit same-origin workers and WebAssembly (`worker-src 'self'` and `script-src 'wasm-unsafe-eval'` in addition to existing directives). Test the policy in the target deployment.

The lexical search remains server-rendered; browser vectors are posted to VuFind for semantic and hybrid searches. They are validated and scoped to a request, while the last query vector may be cached in session storage for navigation. Browser-only mode rejects searches that lack a browser vector, including noninteractive integrations; audit feeds, saved searches, and semantic similar-items features before enabling it. The diagnostic feedback form stores user-submitted reports in the configured VuFind database; verify CAPTCHA and operator access in the deployment.

To roll back, set `query_vector_source = server` and restore a compatible server embedding service and its configuration. Reindex only if changing the model used by the index. No Solr schema or data is changed by this application patch.
