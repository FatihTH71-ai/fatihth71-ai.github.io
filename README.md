# hit-box-input-display

Browser input display of Hit Box arcade controllers

## Supported inputs

Everything is merged into the same on-screen buttons, so you can mix sources.

| Source | How it works |
| --- | --- |
| **XInput** pads | Reported by the browser with the "standard" layout, works out of the box |
| **SDL** pads | Same standard layout; you can also paste a line from SDL_GameControllerDB for pads that report a wrong layout |
| **DirectInput** / generic HID pads | Buttons, axes and the hat switch are read directly; use **Learn** if your stick's buttons are numbered differently |
| **Keyboard** | Every button can have up to 3 keys, all rebindable |

Browsers do not expose XInput, DirectInput or SDL as separate APIs. They all come through the
Gamepad API, and the browser/OS handles the protocol. The page labels each pad as
XInput, SDL / standard or DirectInput / generic based on what the browser reports.
Browsers only list a controller after a button has been pressed on it once.

## Settings

Open **Input settings** (or press **F2**).

- **Controller**: pick one controller or use all of them, remap with **Remap all** or per button with **Learn**, reset, or import an SDL mapping string.
- **Buttons**: set, add or clear keyboard keys for each button.
- **Hotkeys**: rebind the overlay shortcuts. Defaults: F2 settings, F3 theme, F4 logo orientation, F6 keyboard on/off. Modifier combos such as Ctrl + Shift + H work too.
- **Options**: keyboard on/off, left stick drives directions, axis threshold, export / import / reset.

Settings are saved in the browser (localStorage) per controller id.
Keyboard input and hotkeys need the page window to be focused. Controller input does not.

## OBS Studio instructions

Add `?clean` to the page address to hide the headings and options and make the background transparent.

### Window Capture Source

1. Open up the **index.html** page in a web browser
2. Add a new source for **Window Capture**
3. Choose **Create new** and a name you like such as **Hit Box Input Display** and click **OK**
4. For the Window choose the web browser where **index.html** is open and click **OK**
5. In the sources for the scene right-click the one you just added and click on **Filters**
6. Add a new filter for **Crop/Pad**
7. Increase the **Top** and **Bottom** values to clean up the input display as you like and click **Close**
8. Position your display and size it however you like in your overlay

### Browser Source and Suggested Values

1. Add a new source for **Browser**
2. Choose **Create new** and a name you like such as **Hit Box Input Display** and click **OK**
3. Check the box for **Local file**
4. Click on **Browse** and select the **index.html** file
5. Set the **Height** and **Width** to 1000
6. Delete the text inside **Custom CSS**
7. Click **OK**
8. In the sources for the scene right-click the one you just added and click on **Filters**
9. Add a new effect filter for **Crop/Pad**
10. Set the **Bottom** value to 550 and click **Close**
11. Position your display and size it however you like in your overlay

- The layout automatically scales to fill the window; change it under Options > Layout size.
- Note that using Browser Source will not allow changing the theme or logo position, or using keyboard hotkeys
