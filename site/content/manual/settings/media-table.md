---
title: Media Table
description: Media Table sets what the table opens on, how its rows and its media panel look, what a jump to another folder keeps, and how the browser plays a file.
order: 1
where:
  - Settings → Media Table
covers:
  - page:Settings.MediaTable
  - src/Web/Views/pages/settings/media-table.php
  - src/Web/Views/partials/settings/media-table
  - web/assets/js/app/settings-path-translation.js
  - setting:ui.default_sort_field
  - setting:ui.default_sort_direction
  - setting:ui.default_header_visibility
  - setting:ui.default_view_mode
  - setting:ui.default_style_presets
  - setting:ui.default_column_preset
  - setting:ui.default_filter_preset
  - setting:ui.default_library
  - setting:ui.table_grid_lines
  - setting:ui.folder_row_style
  - setting:ui.folder_values
  - setting:ui.tree_guide_lines
  - setting:ui.table_thin_scrollbars
  - setting:ui.table_row_checkboxes
  - setting:ui.table_styled_dividers
  - setting:ui.table_auto_expand_columns
  - setting:ui.table_natural_sort
  - setting:ui.posters_card_size
  - setting:ui.show_poster_in_detail
  - setting:ui.title_tags_in_detail
  - setting:ui.title_tags_order_in_detail
  - setting:ui.title_tags_compact_in_detail
  - setting:ui.show_banner_in_detail
  - setting:ui.external_ids_compact_in_detail
  - setting:ui.media_panel_band
  - setting:ui.media_panel_ratings
  - setting:ui.media_panel_title_tags
  - setting:ui.media_panel_location
  - setting:ui.media_panel_tab_summaries
  - setting:ui.media_panel_connections
  - setting:ui.media_panel_ids
  - setting:ui.media_panel_copy_buttons
  - setting:ui.media_panel_sheet_keep_open
  - setting:ui.media_panel_episode_columns
  - setting:ui.media_panel_selection_columns
  - setting:ui.media_panel_folder_files_columns
  - setting:ui.multiple_library_selection
  - setting:ui.tree_double_click_navigate
  - setting:ui.tree_title_pre_expand_depth
  - setting:ui.tree_expand_all_rows
  - setting:path_nav.recent_paths_max
  - setting:path_nav.favorites_max
  - setting:ui.jump_keeps_filter_preset
  - setting:ui.jump_keeps_search
  - setting:ui.jump_keeps_temp_filter
  - setting:ui.title_keeps_filter_preset
  - setting:ui.title_keeps_temp_filter
  - setting:ui.top_search_all_libraries
  - setting:ui.tags_all_libraries
  - setting:ui.online_presets
  - setting:ui.preset_menu_descriptions
  - setting:path_nav.show_filter_chips
  - setting:ui.path_display
  - setting:ui.check_file
  - setting:ui.check_file_auto_scan
  - setting:ui.bulk_rename_confirm_threshold
  - setting:transcode_dir
  - setting:ui.player_video_transcode
  - setting:ui.player_transcode_resolution
  - setting:ui.player_bitmap_subtitle_mode
  - setting:ui.player_default_volume
  - setting:ui.defer_initial_table_load
  - setting:ui.library_stats_ttl_minutes
  - setting:ui.table_pinned_columns
help:
  - page:Settings.MediaTable
  - subject:client-path-translation#client-path-translation
---

Come here when the {page:MediaTable} opens somewhere you didn't want, when it feels slow, or when a file won't play in the browser. Most settings decide what the table starts with, and the table's own toolbar changes the same things for the current visit. [Views](../media-table/views.md), [Columns](../media-table/columns.md), [Filters](../media-table/filters.md), [Styles](../media-table/styles.md), and [The media panel](../media-table/the-detail-panel.md) describe the table itself.

## Defaults

*Last Used* in a list below remembers your last choice, across browsers and visits. Any other choice opens the table with it every time.

| Setting | What it does |
|---|---|
| {setting:ui.default_sort_field} | The sort used when the column preset has none of its own: *File Path*, *File Size*, *Filename*, *Title*, *Release Year*, or *File Added*, which are the names the column picker gives them. |
| {setting:ui.default_sort_direction} | *Ascending*, A to Z and oldest first, or *Descending*. |
| {setting:ui.default_header_visibility} | Whether the media panel above the table is shown, hidden, or as you left it. |
| {setting:ui.default_view_mode} | *Flat View* lists every file, *Folder View* groups files under their folders, *Tree View* shows the folder tree, and *Posters View* shows each title's poster. |
| {setting:ui.default_style_presets} | The style presets that are on: *All Styles*, *None*, *Last Used*, or the presets you check. *All Styles* leaves out [hidden presets](../media-table/styles.md#hide-a-preset), and the list offers them under *Hidden*. |
| {setting:ui.default_column_preset} | The column preset. *Built-In Columns* is the set of columns Tabularr comes with. *Posters View* remembers its own preset, which starts as *Built-In Columns*, and shows its columns after the view's five fixed ones. |
| {setting:ui.default_filter_preset} | The filter preset. *No Preset* applies no filter preset. |
| {setting:ui.default_library} | The libraries the table shows: *All Libraries*, *Last Used*, or one library. |

## Appearance

| Setting | What it does |
|---|---|
| {setting:ui.table_grid_lines} | Draws a line between the table's rows. When this setting is off, the table draws no lines between rows, and the row under the pointer and the selected rows are still highlighted. It is in the table options too. |
| {setting:ui.folder_row_style} | How folder rows stand apart from file rows. *Normal* draws a folder row as a file row, *Dim* draws a folder's name and values in a quieter color that still reads, *Shaded* gives folder rows a slightly different background, and *Accent* draws a folder's name and values in the accent color. File rows never change. *Dim* is the default. It is under *Display* in the table options too. |
| {setting:ui.folder_values} | Folder rows in *Folder View* show what the files inside them share in the table's columns, with their total size and duration and their newest dates. When this setting is off, each folder row shows its name alone, so the folders stand apart from the files, and Tabularr doesn't ask for the values. It is off by default, because the table looks neater without the values, and it is in the *Folder View* group of the table options too. |
| {setting:ui.tree_guide_lines} | *Tree View* draws a thin line from each open folder down to its last row. It is off by default and is under *Display* in the table options too. |
| {setting:ui.table_thin_scrollbars} | The table's scrollbars are slim and in the theme's color. When this setting is off, the table uses the system's own scrollbars. |
| {setting:ui.table_row_checkboxes} | Each row shows a checkbox, and the header has one that checks every row. When this setting is off, you select rows with Ctrl+click, or Cmd+click on a Mac, and Shift+click, and *Quick Select Mode* in the table options shows the checkboxes until you turn it off. |
| {setting:ui.table_styled_dividers} | Draws dividers between the values of several tracks in one cell. Turn it off if a large preset feels slow. On unless you turn it off. |
| {setting:ui.table_auto_expand_columns} | Fits *Auto* and *Fit Content* columns to the first rows when the table opens, and widens them to fit the rows that load as you scroll and a tree folder's files when you open it, which makes opening a little slower. When this setting is off, every column opens at the width its preset sets. Either way, *Auto* columns get narrower in a narrow window, but with the setting on, never narrower than the rows they were fitted to. It is on by default and is under *Display* in the table options too. |
| {setting:ui.table_pinned_columns} | Pinned columns stay in place while the table scrolls sideways. When this setting is off, every column scrolls with the rest. It is in the table options too. Advanced. |
| {setting:ui.table_natural_sort} | Numbers in names sort by value, so 9 comes before 10. A large library loads more slowly with it on. Off until you turn it on. |
| {setting:ui.posters_card_size} | How large [*Posters View*](../media-table/views.md#posters-view) shows each title's poster: *Small*, *Medium*, or *Large*. It is in the table options too. |

## Media Panel

The media panel above the table shows the selected title. Its band is the strip with the title, and its sheet is the area under the band that the tabs open.

| Setting | What it does |
|---|---|
| {setting:ui.show_poster_in_detail} | Shows the title's poster. On unless you turn it off. |
| {setting:ui.title_tags_in_detail} | How tags that don't fit beside the title are folded: *Fit to Row*, *Group Sources When Full*, *First Three*, or *One Chip*. A tag that doesn't fit goes into a +N chip. |
| {setting:ui.title_tags_order_in_detail} | *Manual Tags First* puts the tags you set ahead of rule and app tags, or choose *Alphabetical*. The last tags in the order are folded first. |
| {setting:ui.title_tags_compact_in_detail} | A tag set by a rule or a connection doesn't show its wand marker. On unless you turn it off. |
| {setting:ui.show_banner_in_detail} | The background of the panel's header and of the library band: *Banner*, *Fanart*, or *None*. A title without the chosen one uses the other, then its poster, then a placeholder picture, and *None* shows the placeholder for every title but an album. An episode's still comes first unless *None* is chosen, and an album's fanart comes first whatever is chosen. |
| {setting:ui.external_ids_compact_in_detail} | The TVDB, TMDB, and IMDb chips show only each site's name. Off until you turn it on. |
| {setting:ui.media_panel_band} | *Full* draws the band 122 px tall, with tabs that open the sheet, and *Slim* draws it as one line 44 px tall, whether it shows the library, a file, or a selection, so the table stays where it is when you click a row or clear the selection. On the slim line, the *Explore Library* button still opens the library's drawer under it, and the band options button beside it sets the band back to *Full*. |
| {setting:ui.media_panel_ratings} | The band shows the first two ratings a title has, in the order IMDb, TMDB, Rotten Tomatoes, and Metacritic. On unless you turn it off. |
| {setting:ui.media_panel_title_tags} | The title line shows the tags set to show in the panel. On unless you turn it off. |
| {setting:ui.media_panel_location} | *Library and Title Folder* shows the library and the title folder, *Full Folder Path* the whole folder, and *Off* nothing. |
| {setting:ui.media_panel_tab_summaries} | The tabs show a short summary or a count beside their names. On unless you turn it off. |
| {setting:ui.media_panel_connections} | The band links to the title in each media manager and media server that has it. On unless you turn it off. |
| {setting:ui.media_panel_ids} | The band links to the title on TVDB, TMDB, and IMDb, and to an album and its artist on MusicBrainz. On unless you turn it off. |
| {setting:ui.media_panel_copy_buttons} | Copy buttons stay visible instead of only appearing when you point at them. Off until you turn it on. |
| {setting:ui.media_panel_sheet_keep_open} | The sheet stays open on the tab you used last as the selection changes and across page loads. The pin beside its close button does the same. Off until you turn it on. |
| {setting:ui.media_panel_episode_columns} | The columns the *Episodes* and *Tracklist* tabs compare. The *Columns* menu above that list changes the same setting. |
| {setting:ui.media_panel_selection_columns} | The columns the selection band compares when two or more rows are selected. |
| {setting:ui.media_panel_folder_files_columns} | The columns a folder's *Files* tab lists beside each name. |

## Navigation

| Setting | What it does |
|---|---|
| {setting:ui.multiple_library_selection} | You can pick several libraries in the library menu. When this setting is off, choosing a library switches to it and closes the menu. |
| {setting:ui.tree_double_click_navigate} | In *Tree View*, double-clicking a folder makes it the new top of the tree. When this setting is off, double-clicking a folder opens or closes it in the tree. |
| {setting:ui.tree_title_pre_expand_depth} | Going to a title folder in tree view also opens this many levels of its subfolders. 0 opens none. The default is 1, and the field takes 0 to 5. |
| {setting:ui.tree_expand_all_rows} | The most rows *Expand All* opens in *Tree View*: 5,000, 10,000, 25,000, or 50,000. A higher limit opens more folders and takes longer, because the rows arrive in parts of 5,000, one after another. It is in the *Tree View* group of the table options too. |
| {setting:path_nav.recent_paths_max} | How many recent folders the path bar remembers. The default is 50, and the field takes 1 to 500. Advanced. |
| {setting:path_nav.favorites_max} | How many folders the path bar can pin as favorites. The default is 50, and the field takes 1 to 500. Advanced. |

## Filters

These decide what is kept when you go to another folder or library, and when you open a title.

| Setting | What it does |
|---|---|
| {setting:ui.jump_keeps_filter_preset} | The filter preset stays. When this setting is off, the filter preset goes back to *No Preset*. |
| {setting:ui.jump_keeps_search} | The search text stays. When this setting is off, the search text is cleared. |
| {setting:ui.jump_keeps_temp_filter} | A temporary filter, such as a tag or a person from the top search, stays. When this setting is off, the temporary filter is cleared. |
| {setting:ui.title_keeps_filter_preset} | Opening a title from a poster or the top search keeps the filter preset. When this setting is off, the filter preset goes back to *No Preset*. |
| {setting:ui.title_keeps_temp_filter} | Opening a title from a poster or the top search keeps the temporary filter. When this setting is off, the temporary filter is cleared. |
| {setting:ui.top_search_all_libraries} | A search from the top bar looks only in the library and the folder that the {page:MediaTable} page shows. When this setting is off, which is the default, the search looks in every library and leaves the current folder. |
| {setting:ui.tags_all_libraries} | A tag from the path bar shows its titles in every library. When this setting is off, the tag shows its titles only inside the current folder and the chosen libraries. |
| {setting:path_nav.show_filter_chips} | The path bar shows the active filters and the chosen libraries as chips. On unless you turn it off. |

## Presets

| Setting | What it does |
|---|---|
| {setting:ui.online_presets} | *Templates* in the preset builders offers [presets from the website](../media-table/columns.md#presets-from-the-website). Tabularr asks presets.tabularr.com for its list of presets at most once a day, asks once for each preset you preview, and tells the site once more when you save one. It asks from the server Tabularr runs on, so the website sees this server's internet address. It is off on a new install. When this setting is off, the saved list is deleted and Tabularr asks the website nothing, except for a preset's link you paste into *Import* and a preset you send from the website, which you ask for yourself. The Features step of {page:Setup} shows the same switch, so you can choose it before the first scan. |
| {setting:ui.preset_menu_descriptions} | A menu of presets shows each preset's description under its name, or hides it. *Automatic*, the choice on a new install, hides the descriptions in the *Styles*, *Columns*, and *Filters* menus of the {page:MediaTable} page and in the *Preset* menus of the column, filter, and style builders, whose preset names already say what they show, and shows them in every other menu of presets, such as *Task Presets* in the *Run Task* dialog. *Templates* in the builders shows them either way. *Show* shows them in every menu, and *Hide* in none. A hidden description appears when you point at the preset. |

## Client Path Translation

Every setting here is advanced. It shows paths the way the computer you browse from sees them, such as `Z:\Movies` for the server's `/media/movies`.

| Setting | What it does |
|---|---|
| {setting:ui.path_display} | *Server Paths* shows and copies paths as the server stores them. *Client Paths* translates them with the table below. |
| {setting:media_table.client_filesystem} | *Windows* or *Linux / macOS*, the path style of the computer you browse from. |
| The mappings | Each pairs a *Server Path* with the *Client Root* that leads to it. *Add Mapping* adds a row. |

*Save Path Translation* saves the filesystem and the mappings separately from the page's *Save*.

## File Checks

| Setting | What it does |
|---|---|
| {setting:ui.check_file} | Each row's status lane shows when its file is missing from disk or has changed since the last scan, filling in a moment after you stop scrolling. Each check asks the disk for the file's size and time, which takes longer on a network share. On unless you turn it off. |
| {setting:ui.check_file_auto_scan} | When that check finds a missing or changed file, a scan of its folder starts automatically. On unless you turn it off. |
| {setting:ui.bulk_rename_confirm_threshold} | Bulk renaming a folder asks first when the folder and its subfolders contain more than this many files. The default is 100, and the field takes 1 to 10,000. |

## Playback

| Setting | What it does |
|---|---|
| {setting:transcode_dir} | The working folder for converting videos to play in the browser. If blank, Tabularr uses `transcode` in the data folder. A library's own folder, or one that contains a library, is refused when you save. |
| {setting:ui.player_video_transcode} | What happens when the browser can't play a video, such as HEVC in some browsers: *Ask Me Each Time*, *Always Convert*, or *Never Convert*. A conversion to H.264 runs on the server for as long as the preview is open, and stops when you close it. *Remember My Answer and Stop Asking* in the prompt saves your answer here. With *Never Convert*, the preview still offers *Convert and Play This Once*. |
| {setting:ui.player_transcode_resolution} | The largest size a converted video can be: *Source Resolution*, or up to 1080p, 720p, or 480p. A smaller video keeps its size. |
| {setting:ui.player_bitmap_subtitle_mode} | How PGS and VobSub subtitles, which are pictures, are shown. *Browser Renderer* draws them in the browser at no cost to the server. The two burn-in choices convert the video on the server with the subtitles drawn in. It applies in any browser that hasn't made its own choice. |
| {setting:ui.player_default_volume} | The volume a preview starts at, from 0 to 100. After that, the browser remembers your last change. |

## Performance

Every setting here is advanced.

| Setting | What it does |
|---|---|
| {setting:ui.defer_initial_table_load} | The page appears first and loads the table afterwards, which feels faster on a slow connection. On unless you turn it off. |
| {setting:ui.library_stats_ttl_minutes} | Library statistics older than this are counted again in the background when the library's drawer shows them, and the older figures show until the new ones are ready. *Recalculate Now* counts them at once. The default is 360 minutes, and the field takes 1 to 10,080. |

## Pitfalls

### The table ignores a default

A default applies every time the table opens, unless the page's address says otherwise. *Last Used* opens with your last choice instead. A link copied from the address bar includes its own view, sort, and filters.
