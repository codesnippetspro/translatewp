import domReady from '@wordpress/dom-ready';

import { watchPreviews, type ElementorPreviewData } from '@/apps/elementorPreview';

import '@/apps/translatewp/style.css';

domReady(() => watchPreviews((window as unknown as { TranslateWPElementorPreview?: ElementorPreviewData }).TranslateWPElementorPreview));
