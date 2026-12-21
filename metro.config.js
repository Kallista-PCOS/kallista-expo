const { getDefaultConfig } = require('expo/metro-config');

const config = getDefaultConfig(__dirname);

// Explicitly handle image extensions so Metro treats them as assets, not modules
config.resolver.assetExts.push('png', 'jpg', 'jpeg', 'webp', 'gif');

module.exports = config;