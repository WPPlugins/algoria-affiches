=== Algoria Affiches ===
Contributors: algoriasarl
Tags: affiches, algoria, tools
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.2
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Make flyers interactive. Recognize phone numbers, addresses, dates and QR codes locally, then review links on the original image.

== Description ==

Make flyers interactive. Recognize phone numbers, addresses, dates and QR codes locally, then review links on the original image.

Open Tools and choose Algoria Affiches. Pick an image in the media library. Check the proposed links, adjust their labels and positions, then publish. Copy the generated shortcode into a Shortcode block, for example [algoria_affiches id="123"] with your own ID.

The browser reads French text and QR codes locally. You can also add links manually. A text link list accompanies the clickable areas for keyboard and screen reader users. No account, subscription or external OCR service is needed. The optional, separately installed Plus add-on is distributed by Algoria outside the directory.

Each site administrator controls the configuration. The interface and included guide are currently in French. See guide-fr.txt for details and privacy information.

== Installation ==

1. Install and activate WordPress.
2. Activate this plugin in your WordPress dashboard.
3. Open Tools and follow the instructions.

== Changelog ==

= 1.0.2 =
* Sanitize link destinations before saving. Keep existing posters and shortcodes when updating storage names.
* Load the OCR worker, engine and French language data from this plugin, including library defaults.

= 1.0.1 =
* Changed the display name to Algoria Affiches. Existing shortcodes are unchanged.

= 1.0.0 =
* First release.

== Resources ==

Local OCR and QR processing. No image is sent to an external service. Clicking a map or calendar link may open Google Maps or Google Calendar. See https://policies.google.com/privacy and https://policies.google.com/terms .

Apache 2.0 dependencies. Sources and build instructions at https://github.com/naptha/tesseract.js , https://github.com/naptha/tesseract.js-core , https://github.com/tesseract-ocr/tessdata_fast and https://github.com/cozmo/jsQR/tree/v1.4.0 .

Local build notes for Tesseract.js 7.0.0

Start with the dist files tesseract.esm.min.js and worker.min.js from the tesseract.js 7.0.0 npm package.
In the ES module, set the default workerPath to new URL("./worker.min.js", import.meta.url).href.
In the worker, resolve the default language directory and core script with new URL("./", self.location.href).href and new URL("./tesseract-core-lstm.wasm.js", self.location.href).href.
Place the worker, engine and uncompressed fra.traineddata together in ocr/. The admin also supplies these local paths explicitly.
