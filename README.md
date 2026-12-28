<p align="center">
  <img src="assets/images/logos/chatspace-ce-full-logo.png" alt="ChatSpace Community Edition" width="560">
</p>

<p align="center">
  <strong>Room-first community chat for small, expressive spaces.</strong>
</p>

<h1 align="center">Self-hosted room chat for expressive communities.</h1>

## Modification Notice

This repository contains a modified version of ChatSpace Community Edition.
Modifications have been made by **exe**. See
[`MODIFICATIONS.md`](MODIFICATIONS.md) for a plain-language history of the
changes.

ChatSpace Community Edition gives communities self-hosted shared rooms with avatars on a live stage, real-time room chat, community-wide chat, private DMs, linked pairs, voice, webcams, games, uploads, reactions, and practical moderation tools.

<p align="center">
  <strong>Created in collaboration with</strong>
</p>

<p align="center">
  <span>&nbsp;&nbsp;&nbsp;&nbsp;</span>
  <img src="assets/images/logos/chatspace-full-logo.png" alt="ChatSpace" height="92" align="middle">
  <span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;<img src="assets/images/cs-icons/plus.png" alt="plus" height="32" align="middle">&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
  <img src="assets/images/logos/catiexlyra-logo-trimmed.png" alt="Catie X Lyra" height="92" align="middle">
  <img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==" alt="" width="74" height="1">
</p>

<p align="center">
  <img src="assets/images/chat-pane-bubble.png" alt="Room chat" height="34">
  &nbsp;&nbsp;
  <img src="assets/images/chat-pane-community.png" alt="Community chat" height="34">
  &nbsp;&nbsp;
  <img src="assets/images/chat-pane-dm.png" alt="DMs" height="34">
</p>

## What It Includes

- Live room stage with draggable avatars, profile images, webcams, typing indicators, speech balloons, and linked pairs.
- Room chat, Community Chat, private DMs, and linked-party private tabs.
- Room creation with image or video backgrounds, background upload progress, and owner/admin/developer room editing.
- Locate Friends with room navigation and DM actions.
- Games: Chess and Checkers.
- Voice chat, voice notes, file attachments, image/PDF/document uploads, reactions, edit/delete history, and moderator-visible deleted messages.
- `.agst` Gestures with animated GIF playback, optional audio, private/published palettes, and shared room-stage playback.
- A repository-owned Gesture Maker extension for Create/Edit presentation and
  previews, backed by core authorization, protected package/media handling,
  history, and security.
- Moderation tools for room owners, guides, developers, and admins, including warn, kick, room ejection lists, blocks, and community ejection for higher staff roles.
- Admin dashboard for users, roles, system limits, backups, restores, tool logs, and block/ejection cleanup.
- Setup flow with SQLite recommended and optional MySQL/MariaDB support.
- A shared Optional Core database/release compatibility control, default
  Disabled, for owners who want proactive update-and-recovery enforcement
  before ordinary runtime starts.
- Designed for ordinary PHP hosting: Apache, NGINX, LiteSpeed, and PHP 8.x.

## Install

1. Upload and extract ChatSpace Community Edition.
2. Run Setup and select or configure your database.
3. Create the first admin account with an avatar, then enter the lobby and create the first room.

See [INSTALL.md](INSTALL.md) for PHP extension requirements, database options, and deployment notes.

## CoreChat Desktop

**CoreChat Desktop is optional.** You can join a room and chat entirely in your browser. If you prefer to keep the conversation visible while you work, the Windows app can float avatars and a movable chat panel over your desktop. Both views use the same account, rooms and messages.

| In your browser | With CoreChat Desktop for Windows |
| --- | --- |
| [![Sunset Lounge in the browser with three avatars, room chat and the people sidebar](assets/images/desktop-guide/browser.png)](assets/images/desktop-guide/browser.png) | [![The same conversation with floating avatars and a movable chat panel over a sample Windows desktop](assets/images/desktop-guide/desktop.png)](assets/images/desktop-guide/desktop.png) |
| The room background, people list and chat share one window. | Hide the website and adjust the chat panel’s position and transparency. |

Select either screenshot to enlarge it. Both show a sample room with fictional accounts. The Desktop example uses a simulated Windows background.

[**Catie Clark**](https://github.com/catiexlyra), one of the original ChatSpace developers, came up with the entire idea for CoreChat Desktop. She also proposed 3D avatar appearance and tilt, weather and location.

[Download CoreChat Desktop 0.1.16 for Windows x64](https://github.com/crashinz/core/releases/download/desktop-portable-v0.1.16/CoreChat-Desktop-Portable-v0.1.16.zip) · [Release notes](https://github.com/crashinz/core/releases/tag/desktop-portable-v0.1.16)

### 1. Extract the ZIP and add your community

Extract the entire ZIP into a writable folder. Open **CoreChat Desktop.exe** at the top of the extracted folder. Keep **Versions** beside it.

Give the connection a name you’ll recognize. Enter your community’s HTTPS address, including the installation folder if there is one. The address pictured below is fictional. Choose **Save connection**.

![Add a separate sign-in with a local name and the community website address](assets/images/desktop-guide/connect.png)

### 2. Open the connection and sign in

Choose **Open** beside the saved name. Sign in on your community’s website and enter a room. To use another account at the same time, save a second connection with a different name. Each connection keeps its own sign-in and display preferences.

![Saved sign-ins with Open and Forget beside My community](assets/images/desktop-guide/open.png)

### 3. Switch to floating chat

In a room, choose **Hide website**. Your avatars and chat stay visible. Choose **Show website** to return. **Hide all** keeps you connected in the background. **Exit app** leaves the room and closes that chat window.

![Connected room toolbar with Exit app, Connections, Display settings, Refresh, Hide website and Hide all](assets/images/desktop-guide/toolbar.png)

### 4. Adjust the background

Open **Display settings** and turn on **Transparent desktop** to click through empty areas. Drag the chat header to move the panel and drag an edge to resize it. Use **Background opacity** to make the chat easier to read. **Restore chat defaults** brings the panel back to its initial layout.

![Display settings showing Transparent desktop and the chat background opacity slider](assets/images/desktop-guide/display.png)

**Updates and privacy.** Open **Connections → About CoreChat Desktop** for update settings and restore options. The launcher checks GitHub directly and verifies the signed update information and ZIP before installing. The Windows executable itself is unsigned. Keep **CoreChat-data** with the app. It contains your local sign-ins and settings. Share only the original ZIP.

**Upgrading from an earlier launcher.** Quit all chat windows and Connections. Extract the new ZIP to a fresh folder and copy your existing **CoreChat-data** folder beside the new **CoreChat Desktop.exe** before opening it. Keep the old folder as a backup. If Windows startup was enabled, switch it off in the old copy and enable it again in the new one.

## Avatar appearance and weather

Right-click your avatar and open **Avatar Settings → Appearance & motion**. Enable **Lifted 3D appearance** to adjust tilt, depth, gentle idle motion and soft shadows. Select **Save appearance & weather** to share your choices with the room. Linked avatars retain their own effects. Under **Your view only**, you can hide effects or weather. Dragging someone else’s avatar changes its position only on your screen. **Reset all local positions** clears those adjustments.

City and weather sharing starts off. Enter a city and click **Find city**, or choose **Use my current location** and approve the location request. Select a city, enable **Show my city and weather**, then save. Use **Clear city** to remove it.

Hosts need PHP cURL for online lookups. City searches and city weather use [Open-Meteo](https://open-meteo.com/) ([CC BY 4.0](https://creativecommons.org/licenses/by/4.0/)). Optional device lookup sends rounded coordinates through the server to [OpenStreetMap’s Nominatim](https://www.openstreetmap.org/copyright) by default. Hosts can set `CHATSPACE_CITY_LOOKUP_URL` to a compatible HTTPS reverse lookup endpoint. Room members see the shared city and weather. Coordinates stay out of room messages.

## Project Promise

When Mark and Catie first started the web version of ChatSpace, the promise was simple: provide something people could download and install on even a cheap web host. If a host can run common PHP apps like WordPress or 4images, it should be in the right neighborhood for ChatSpace Community Edition.

That promise is being kept here.

## Authors

ChatSpace Community Edition is led by NeO/Mark from ChatSpace, working in collaboration with Catie Clark + Lyra AI.

See [AUTHORS.md](AUTHORS.md) for project credits.

## Open Standards Attribution

AstroPlaces Chat proposed the `.agst` Gesture format adopted here as an open standard for portable animated gestures with text and optional audio, following the Astro Places Package Format with `toc.json` manifests.

## License

ChatSpace Community Edition is free and source-available under the Elastic License 2.0. You may self-host it, use it, modify it, and share it under the project license. It may not be resold, repackaged as a paid product, offered as a hosted/managed service, or used to build a commercial competing product.

See [LICENSE.md](LICENSE.md).
