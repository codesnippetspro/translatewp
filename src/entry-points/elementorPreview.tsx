import domReady from '@wordpress/dom-ready';

import { watchPreviews, type ElementorPreviewData } from '@/apps/translatewp/elementorPreview';

import '@/apps/translatewp/style.css';

domReady(() => watchPreviews((window as unknown as { TranslateWPElementorPreview?: ElementorPreviewData }).TranslateWPElementorPreview));
