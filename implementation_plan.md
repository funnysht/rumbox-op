# Implementation Plan - Roombox Constructor and Monitor

We will develop a new admin-only visual constructor and monitor module. This module will allow administrators to visually layout the production logic of roomboxes using SVG blocks (representing materials or details processed at different workshops) and arrows (representing dependencies/flow).

Key features:
1. **Access Restriction**: Only available to users with role `admin` or name `admin`.
2. **Visual Flowchart Designer**: Draw nodes (blocks) and connections (arrows) on an interactive SVG canvas.
3. **Database Propagation**: Automatically insert new block items into the corresponding workshop JSON databases (with quantity `0`) when saving.
4. **Interactive Monitor**: Switch to Monitor mode, select any roombox, view its visual structure, and click on any block to see its current real-time quantity in that workshop's database.

---

## User Review Required

> [!IMPORTANT]
> The database schema of the workshops is kept as a simple key-value structure in JSON files (e.g. `{"Item Name": quantity}`).
> - When saving a roombox configuration, we will automatically scan the blocks. If a block's item name is not in the database of its assigned workshop, it will be added with a default quantity of `0`.
> - Existing entries in the workshop databases will **not** be modified, overwritten, or deleted to prevent data loss.

---

## Open Questions

None at this time. The requirements are clear and align perfectly with the current lightweight PHP/JSON setup of the codebase.

---

## Proposed Changes

### Configuration and API Layer

#### [MODIFY] [index.php](file:///Ubuntu/var/www/html/rumbox-op/index.php)
- Handle the `constructor_api` request query string at the top of the file before rendering any HTML. This API will load/save roombox layouts, delete them, and load stock balances.
- Add the `Конструктор` tab to the header navigation. This button will only render for `admin` users.
- Add the `<section id="constructor" class="tab-content">` container that includes `components/constructor.php`.

---

### Component and UI Layer

#### [NEW] [constructor.php](file:///Ubuntu/var/www/html/rumbox-op/components/constructor.php)
- Visual component layout:
  - **Left control panel**: Switch between "Editor" and "Monitor" modes, select a roombox, create a new roombox, name input, and editor tools (Add Block, Link Blocks, Save/Delete buttons).
  - **Main Canvas**: A large SVG container displaying a grid pattern, rendered blocks, and connecting paths.
- Canvas interactivity (via vanilla JavaScript inside the component or a dedicated script):
  - **Drag-and-Drop**: Drag blocks around the canvas; connection arrows follow automatically.
  - **Link Blocks**: Visual tool where clicking Block A, then Block B creates an arrow between them.
  - **Edit Block Details**: Click or double-click on a block in Editor mode to change its item name, change its workshop (which changes its color theme), or delete it.
  - **Interactive Popover**: In Monitor mode, click any block to display a floating popover showing:
    - Workshop name.
    - Item name.
    - Current stock quantity (colored red if low, green if healthy).

---

### Styling Layer

#### [MODIFY] [style.css](file:///Ubuntu/var/www/html/rumbox-op/css/style.css)
- Add CSS styles for the constructor container (grid layout, side control panel, SVG canvas, active linking states).
- Styles for SVG elements (nodes, grids, paths, connection markers, hover states).
- Tooltip/popover styles for displaying block information in Monitor mode.

---

## Verification Plan

### Automated Tests
- No automated testing framework is currently used in this repository. All verification will be done via manual inspection and browser verification.

### Manual Verification
1. **Role Check**: Log in as a worker (e.g., `Яна`) and verify that the `Конструктор` tab is hidden and inaccessible.
2. **Access Check**: Log in as `Наташа` (admin) and verify that the `Конструктор` tab appears.
3. **Roombox Creation**:
   - Create a new roombox called "Румбокс Кофейня".
   - Add several blocks, assign them to different workshops, and drag them into positions.
   - Link them with arrows.
4. **Database Propagation**:
   - Save the roombox.
   - Open the workshop JSON database files (e.g. `data/laser.json` or `data/assembly.json`) and verify that the newly added block items have been initialized with `0` if they did not exist.
5. **Flowchart Editing**:
   - Reopen "Румбокс Кофейня", move a block, and save. Verify that coordinates are saved correctly.
6. **Stock Monitor**:
   - Switch to "Monitor" mode.
   - Click on the blocks and verify that the real stock level is shown.
   - Modify the stock level of one of the items in the "Base" tab.
   - Go back to the monitor, click the block, and verify that the stock quantity is updated.
