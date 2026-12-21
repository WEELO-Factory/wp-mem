# Pages, navigation and search

[Audit summary](README.md) · [Worksheet](criteria.csv) · [Writing](writing.md) · [Pages](pages.md) · [Databases](databases.md) · [Collaboration](collaboration.md) · [Portability](portability.md)

**20 features · 52 criteria** · 29 covered · 14 partial · 8 Notion · 1 hands-on

Use an owner, a second editor and a reader. Build two private branches, a link from another page and a search phrase shared across a page, a record and a discussion.

Each check keeps its original issue number and checklist position. Evidence links point to the release source. Browser links name the spec and line, unit links point to the model test, and API links point to the PHP checks run over both REST and local MCP.

### [#20](https://github.com/WEELO-Factory/wp-mem/issues/20) Create, organize and manage pages

Catalog 223 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-3owtsRuQ5df7v5hWADBJR) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L97)

4 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L6) · 3 browser tests in [pages 122](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L122), [pages 161](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L161), [pages 210](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L210)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #20.1 | **Covered** | Create and edit a draft, choose a parent, publish it and find it by title in the page list. | Draft editing, choosing a parent, publishing and title lookup are exercised across the workspace, Gutenberg and the Pages list. | [pages 122](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L122) · [pages 161](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L161) · [pages 252](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L252) |
| #20.2 | **Covered** | Change its publication status and move it to the trash. Verify that readers see only the versions they can access. | Publishing, trashing and restoring run in WordPress. Reader checks exclude draft, private and trashed pages from navigation and search. | [pages 161](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L161) · [pages 210](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L210) · [API pages 25](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/pages.php#L25) |
| #20.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Create, publish, find and trash the same nested draft. Compare which version a reader can reach at each step. | Compare live |

### [#21](https://github.com/WEELO-Factory/wp-mem/issues/21) Nest pages under one another

Catalog 197 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-6fFE9q4ZeN2qgvb7ELqgMC) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L98)

3 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L227) · 2 browser tests in [pages 252](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L252), [pages 289](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L289)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #21.1 | **Covered** | Build a project page with a child brief and a meeting note beneath the brief. | The project, brief and kickoff note form a three-level hierarchy in Gutenberg and the workspace. | [pages 252](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L252) |
| #21.2 | **Covered** | Reopen all three pages and check the parent settings and the hierarchy shown in navigation. | Reopening via subpages, the stored parent-child hierarchy and successively deeper tree indentation agree. | [pages 252](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L252) · [pages 289](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L289) · [API pages 410](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/pages.php#L410) |
| #21.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Open a three-level project from its deepest child. Compare how the sidebar and page controls reveal each parent. | Compare live |

### [#22](https://github.com/WEELO-Factory/wp-mem/issues/22) Move a page to a new parent

Catalog 192 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-6xUmMljPduYQZYViZg73E7) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L99)

4 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L450) · 2 browser tests in [pages 331](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L331), [pages 362](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L362)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #22.1 | **Partial** | Create two parent pages and a child with an incoming link. Move the child to the second parent. | The move retains the subtree. Add a separate source page linking to the child before moving it. | [pages 331](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L331) · [API pages 488](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/pages.php#L488) |
| #22.2 | **Partial** | Confirm the new hierarchy, reopen the child and follow the original reference. Record any URL changes or broken links. | Hierarchy updates and modeled redirects are covered. Follow the old permalink in WordPress after the move and record the final URL and page ID. | [pages 331](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L331) · [unit 450](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L450) · [unit 475](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L475) · [API pages 512](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/pages.php#L512) |
| #22.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Move a linked child to a new parent. Open the original reference in another session and compare where it lands. | Compare live |

### [#23](https://github.com/WEELO-Factory/wp-mem/issues/23) Make a copy of a page

Catalog 106 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-3MAjJw3t37ihx3FFkPHgul) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L100)

4 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L573) · 3 browser tests in [pages 397](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L397), [pages 452](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L452), [pages 495](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L495)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #23.1 | **Partial** | Duplicate a page containing text, nested blocks and media in one action, keeping the relevant page settings and parent. | The browser checks nested blocks, settings and parent. Add a real media attachment to the source and verify it renders on the duplicate. | [pages 397](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L397) · [unit 573](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L573) · [API pages 540](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/pages.php#L540) |
| #23.2 | **Covered** | Open the copy as an independent draft. Confirm editing it leaves the original intact and does not widen access. | The copy opens as a draft. Updating it leaves the source intact, and a reader cannot see the private copy. | [pages 397](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L397) · [pages 495](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L495) · [API pages 602](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/pages.php#L602) |

### [#24](https://github.com/WEELO-Factory/wp-mem/issues/24) Links between pages

Catalog 222 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-2DaGth31ra9BWJ5D8i1qkh) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L101)

4 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L886) · 2 browser tests in [pages 526](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L526), [pages 583](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L583)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #24.1 | **Covered** | Select text in a paragraph, find an existing page by title and insert an internal link. | The editor finds a page by title, excludes a trashed suggestion and saves an internal text link. | [pages 526](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L526) |
| #24.2 | **Covered** | Reopen the saved document and follow the link. Change the destination and check that the visible text remains intact. | Both links reach the expected content. The retargeted link keeps the original visible text. | [pages 526](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L526) · [pages 583](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L583) |
| #24.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Link an existing phrase to a page, then retarget it. Compare search, navigation and preservation of the visible phrase. | Compare live |

### [#25](https://github.com/WEELO-Factory/wp-mem/issues/25) Standalone page references in a document

Catalog 162 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-2im1E7m6TtMXhTbC0CHxeq) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L102)

3 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L1001) · 3 browser tests in [pages 621](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L621), [pages 655](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L655), [abilities 83](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/abilities.spec.mjs#L83)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #25.1 | **Partial** | Create an index page with two standalone references to different child pages using the available linking blocks. | Two independent references render in order. Create both targets as actual children of the index and verify their saved parent IDs. | [pages 621](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L621) · [pages 655](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L655) · [API blocks 755](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/blocks.php#L755) |
| #25.2 | **Partial** | Follow both references from the saved index. Check the titles, destinations and keyboard navigation. | A button works by keyboard and two titles render. Tab to both references on one saved index and activate each to check its destination. | [pages 621](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L621) · [pages 655](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L655) |
| #25.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Build a two-link index and activate both references using the keyboard. Compare labels, focus order and destinations. | Compare live |

### [#26](https://github.com/WEELO-Factory/wp-mem/issues/26) Backlinks to pages that cite the current page

Catalog 038 · Add · [Notion reference](https://www.notion.com/product/all-features#feature-5MAZyEiZkmGpvccXfEyF5Z) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L103)

4 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L1158) · 5 browser tests in [pages 712](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L712), [pages 766](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L766), [pages 785](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L785), [pages 804](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L804), [pages 859](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L859)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #26.1 | **Covered** | Link two pages to a third page and confirm both sources appear on the destination. | The destination lists both citing pages exactly once in the block and the editor panel. | [pages 712](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L712) |
| #26.2 | **Covered** | Remove a link or delete a source page and check that its backlink disappears. | Trash, restoration and unlinking each change the displayed backlink set as expected. | [pages 804](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L804) |
| #26.3 | **Covered** | Confirm readers cannot see titles or links to source pages they lack permission to read. | Reader markup and REST results omit inaccessible titles and links and return only the allowed count. | [pages 859](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L859) |

### [#27](https://github.com/WEELO-Factory/wp-mem/issues/27) Copy a link to a specific block

Catalog 074 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-1AUy4KjtMCJfwBfYgW0RPv) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L104)

4 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L1378) · 4 browser tests in [pages 902](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L902), [pages 938](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L938), [pages 979](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L979), [abilities 98](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/abilities.spec.mjs#L98)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #27.1 | **Covered** | Copy a direct link to a paragraph or another supported content block without manually assigning an anchor. | The editor copies a generated paragraph anchor to the clipboard and the URL resolves to that paragraph. | [pages 902](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L902) |
| #27.2 | **Partial** | Open the link from a separate session before and after rearranging the page. Confirm it still lands on the same block. | Anchor identity survives a move. Open the same copied URL in a second session before and after the move and check the target in the viewport. | [pages 902](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L902) · [pages 938](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L938) · [abilities 98](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/abilities.spec.mjs#L98) |
| #27.3 | **Covered** | Verify that the link respects the page’s existing permissions. | Private text and the target element stay hidden. The reader also gets a 403 when resolving the link. | [pages 979](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L979) |

### [#28](https://github.com/WEELO-Factory/wp-mem/issues/28) Show the path to parent pages

Catalog 047 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-2AESpSFm2z8vdwSX6SMJrX) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L105)

4 unit tests in [pages.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/pages.test.mjs#L1455) · 3 browser tests in [pages 1012](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L1012), [pages 1050](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L1050), [pages 1071](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L1071)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #28.1 | **Covered** | Open a deeply nested page directly and inspect the order of its ancestors in the breadcrumb trail. | The trail lists Workspace, Engineering and RFCs in order above the current page. | [pages 1012](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L1012) · [pages 1071](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L1071) |
| #28.2 | **Covered** | Follow the parent links, move the page to another branch and confirm the trail reflects the new hierarchy. | Parent buttons reach their pages. After the move the trail follows Product and Specs. | [pages 1012](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/pages.spec.mjs#L1012) |
| #28.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Open a deep link and follow its ancestors. Move the page to a second branch and compare the refreshed trail. | Compare live |

### [#29](https://github.com/WEELO-Factory/wp-mem/issues/29) A sidebar for browsing pages

Catalog 274 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-7M74DoGkNYfa8BuK7jdj2t) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L106)

3 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L6) · 3 browser tests in [navigation 20](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L20), [navigation 56](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L56), [navigation 74](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L74)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #29.1 | **Partial** | Browse, expand and collapse the page hierarchy while reading and editing. | Branch controls work while reading. Toggle them with the editor open and confirm the draft stays mounted. | [navigation 20](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L20) · [navigation 56](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L56) |
| #29.2 | **Covered** | Navigate to a nested page and confirm its position stays visible as the active page. | Opening a nested page automatically expands both ancestors and marks the correct row active. | [navigation 56](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L56) |
| #29.3 | **Covered** | Reopen the workspace and confirm each user retains their own navigation state and sees only accessible pages. | Branch state survives reload, differs across accounts and omits restricted pages. | [navigation 20](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L20) · [navigation 74](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L74) · [API navigation 78](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L78) |

### [#30](https://github.com/WEELO-Factory/wp-mem/issues/30) Separate personal and shared areas in the sidebar

Catalog 276 · Add · [Notion reference](https://www.notion.com/product/all-features#feature-5wA3RHJh2J6wttzPbYVaDp) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L107)

5 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L177) · [wp-admin-frame.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/wp-admin-frame.test.mjs#L8) · 3 browser tests in [navigation 104](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L104), [navigation 145](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L145), [navigation 177](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L177)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #30.1 | **Covered** | Give a user a private page and a shared project. Show each in the appropriate sidebar section. | Owners see drafts under Personal and shared work under Shared. The reader sees only accessible entries. | [navigation 104](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L104) · [navigation 145](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L145) |
| #30.2 | **Covered** | Share a private page, then revoke access. Verify that both users’ sidebars reflect the changes without disclosing private titles. | Sharing and revocation update both sidebars and remove the private title from the former recipient. | [navigation 177](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L177) · [API navigation 146](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L146) |

### [#31](https://github.com/WEELO-Factory/wp-mem/issues/31) Pin frequently used pages

Catalog 120 · Add · [Notion reference](https://www.notion.com/product/all-features#feature-3ftPibBro5hufG1A3PcJRZ) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L108)

4 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L261) · 2 browser tests in [navigation 240](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L240), [navigation 288](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L288)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #31.1 | **Covered** | Pin a frequently used page, reopen the workspace and navigate to it directly from favorites. | Pin order persists through reload and selecting the favorite opens the expected page. | [navigation 240](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L240) |
| #31.2 | **Covered** | Remove the pin without affecting the page or anyone else’s favorites. Confirm revoked pages no longer appear. | Unpinning is account-specific. Revoked and trashed pins disappear without removing accessible pins. | [navigation 240](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L240) · [navigation 288](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L288) · [API navigation 181](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L181) |

### [#32](https://github.com/WEELO-Factory/wp-mem/issues/32) Reopen recently visited pages

Catalog 242 · Add · [Notion reference](https://www.notion.com/product/all-features#feature-1yhVjEw88dSFSc6kywdFuv) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L109)

3 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L339) · 2 browser tests in [navigation 325](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L325), [navigation 364](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L364)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #32.1 | **Covered** | Visit several pages, return to one and reopen the workspace. Show each page once in most-recent-first order. | Repeated visits promote a single entry to the front, and the workspace retains the two entries on reopening. | [navigation 325](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L325) · [API navigation 235](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L235) |
| #32.2 | **Covered** | Open a page from the list and verify the history is personal. Omit deleted pages and those the user can no longer read. | Opening from Recent navigates correctly. A second account has its own history and loses access to revoked or trashed entries. | [navigation 325](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L325) · [navigation 364](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L364) |

### [#33](https://github.com/WEELO-Factory/wp-mem/issues/33) Capture a note or task immediately

Catalog 238 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-1qHom5aYYK3wk9TvhKrWID) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L110)

5 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L424) · [wp-admin-commands.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/wp-admin-commands.test.mjs#L14) · 4 browser tests in [navigation 394](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L394), [navigation 445](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L445), [navigation 493](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L493), [navigation 539](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L539)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #33.1 | **Partial** | Capture a note from the current workspace without choosing a destination or losing the page in progress. | A destination-free note keeps the reader on the same page. Repeat while unsaved text and a selection are active in Gutenberg. | [navigation 394](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L394) · [unit 424](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L424) · [API navigation 299](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L299) |
| #33.2 | **Partial** | Capture a task for a chosen project and confirm it appears once in that project with the entered text. | The chosen project shows the title, status and date. Count exactly one persisted row, open it and assert the entered Details too. | [navigation 445](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L445) · [unit 512](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L512) · [API navigation 317](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L317) |

### [#34](https://github.com/WEELO-Factory/wp-mem/issues/34) Find text in the current document

Catalog 125 · Add · [Notion reference](https://www.notion.com/product/all-features#feature-4BS91KP87E0vR32tDned5U) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L111)

5 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L656) · 2 browser tests in [navigation 554](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L554), [navigation 597](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L597)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #34.1 | **Partial** | Find a phrase repeated across paragraphs, headings and list items on a long page. Highlight matches and navigate in both directions. | The short heading, paragraph and list fixture verifies four matches and wraparound. Repeat across multiple screens and check that offscreen matches scroll into view. | [navigation 554](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L554) |
| #34.2 | **Partial** | Show when there are no matches. Close find without altering the document or losing the editing position. | Escape clears highlights without changing text. Verify the actual cursor or selection returns to its prior editing position. | [navigation 597](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L597) · [unit 779](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L779) |

### [#35](https://github.com/WEELO-Factory/wp-mem/issues/35) Search across the workspace

Catalog 322 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-5m127cCsf2FLiLAy7sOjxB) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L112)

3 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L807) · 2 browser tests in [navigation 630](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L630), [navigation 667](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L667)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #35.1 | **Partial** | Place the same phrase in a page, a discussion and a database record. Find all three in one search and open each result in context. | All three result types are found together. Open the page and discussion too, including the matching comment in context. | [navigation 630](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L630) |
| #35.2 | **Partial** | Repeat with restricted access. Confirm hidden items do not leak through titles, excerpts or result counts. | Reader results omit restricted IDs, titles and excerpts. Compare exposed counts with the allowed results before and after adding hidden matches. | [navigation 667](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L667) · [API navigation 443](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L443) · [API visibility 103](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/visibility.php#L103) |

### [#36](https://github.com/WEELO-Factory/wp-mem/issues/36) Narrow search by person, date or content type

Catalog 261 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-6Oq7rZYadocf6DP9q58op5) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L113)

5 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L1019) · 2 browser tests in [navigation 718](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L718), [navigation 778](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L778)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #36.1 | **Covered** | Filter a search by author, date range and content type separately, then combine the filters. | Browser controls apply type, author and date filters. The ability test combines all three. | [navigation 718](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L718) · [navigation 778](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L778) · [API navigation 458](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L458) |
| #36.2 | **Covered** | Check that only items matching all active criteria remain. Remove the filters and confirm the original results return. | Intersections drop nonmatches, and clearing restores the original result set and controls. | [navigation 718](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L718) · [navigation 778](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L778) · [API navigation 458](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L458) |

### [#37](https://github.com/WEELO-Factory/wp-mem/issues/37) Jump to a page from the keyboard

Catalog 240 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-jD24fZQecgSdhj6FcAOiM) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L114)

3 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L1199) · 2 browser tests in [navigation 812](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L812), [navigation 836](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L836)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #37.1 | **Covered** | Open the command palette with a shortcut, type part of a page title and select the intended result without a mouse. | The shortcut focuses the palette and keyboard input opens the expected page ID. | [navigation 812](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L812) |
| #37.2 | **Covered** | Confirm the correct page opens. Repeat with a similar title and verify that cancelling leaves the current page unchanged. | Escape preserves the current route. Arrow selection among similar titles opens the intended visible page. | [navigation 836](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L836) |
| #37.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Find two similarly named pages from the keyboard. Compare ranking, selection, cancel behavior and the resulting page. | Compare live |

### [#38](https://github.com/WEELO-Factory/wp-mem/issues/38) A shared wiki for team knowledge

Catalog 316 · Extend · [Notion reference](https://www.notion.com/product/all-features#feature-7J4tUQdChQRCG1baJNM2Mt) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L115)

4 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L1265) · 3 browser tests in [navigation 884](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L884), [navigation 940](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L940), [navigation 984](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L984)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #38.1 | **Partial** | Create a wiki index that links to maintained guides, policies and decisions within the page hierarchy. | The configured root shows all three sections and nested paths. Follow an index link from each section and check its destination. | [navigation 884](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L884) · [API navigation 551](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L551) |
| #38.2 | **Covered** | Mark a guide as verified or in need of review and confirm the index reflects the change for readers. | Review changes update the badge and totals. A reader sees the allowed status without edit controls. | [navigation 940](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L940) · [navigation 984](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L984) · [API navigation 603](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L603) |
| #38.3 | **Covered** | Check that readers see only wiki pages they are allowed to open. | The restricted page contributes neither a title nor a count, and a private root is also hidden. | [navigation 984](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L984) · [API navigation 611](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L611) |

### [#39](https://github.com/WEELO-Factory/wp-mem/issues/39) In-product help and documentation

Catalog 143 · Verify · [Notion reference](https://www.notion.com/product/all-features#feature-4ZRlyqZkohewCJtWkxE3E8) · [Agent operations](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/docs/wordpress-com-mcp.md?plain=1#L116)

5 unit tests in [navigation.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/navigation.test.mjs#L1533) · [wp-admin-commands.test.mjs](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/wp-admin-commands.test.mjs#L8) · 2 browser tests in [navigation 1030](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L1030), [navigation 1079](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L1079)

| Check | Evidence | Original criterion | Finding or next check | Test source |
| --- | --- | --- | --- | --- |
| #39.1 | **Covered** | From a new user’s perspective, find help for editing a page, sharing it and bringing in existing content. | The workspace help lists editing, sharing and imports, offers topic search and adapts guidance to reader permissions. | [navigation 1030](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L1030) · [navigation 1079](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L1079) |
| #39.2 | **Hands-on** | Follow the available guidance for each workflow. Check whether it describes the visible controls and record missing or misleading steps. | Follow only the displayed instructions as a new user. Record missing or misleading steps for editing, sharing and importing. | [navigation 1030](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L1030) · [navigation 1079](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/e2e/navigation.spec.mjs#L1079) · [API navigation 720](https://github.com/WEELO-Factory/wp-mem/blob/df5e26eb83ceac39272f92984b576d5d59625272/tests/abilities/navigation.php#L720) |
| #39.3 | **Notion** | Compare the workflow with Notion. Record whether it matches, comes close or falls short, with steps to reproduce any meaningful difference. | Follow help for editing, sharing and importing as a first-time user. Record missing steps and any mismatched control names. | Compare live |

[Back to the audit summary](README.md) · [Writing](writing.md) · [Pages](pages.md) · [Databases](databases.md) · [Collaboration](collaboration.md) · [Portability](portability.md)
