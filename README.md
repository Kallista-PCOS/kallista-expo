# Kallista — Expo / React Native App

This is your Kallista app converted from a React web app into a full
**React Native app that runs in Expo Go**, with navigation between all
screens (Login, Sign Up, Onboarding, Home, Log Cycle, Log Symptoms,
Medication Reminders, Exercise, Community, Insights, Settings).

## 1. Install dependencies

Unzip this project, then in a terminal:

```bash
cd kallista-expo
npm install
```

## 2. Point the app at your PHP backend

Your PHP/MySQL backend (the files in `/backend`) still needs to run on
XAMPP/WAMP/MAMP exactly as before. The only change you need to make is
telling the app where to find it, since "Expo Go on your phone" is a
different device than "localhost."

Open `src/api/client.js` and set `API_BASE` to your computer's **LAN IP
address** (not `127.0.0.1` or `localhost`, since the phone running Expo
Go can't reach those):

```js
export const API_BASE = "http://192.168.1.100/kallista-api";
```

How to find your LAN IP:
- **Windows**: open Command Prompt, run `ipconfig`, look for "IPv4 Address"
- **Mac**: System Settings → Wi-Fi → Details, or run `ipconfig getifaddr en0`
- **Linux**: run `hostname -I`

Your phone and computer must be on the **same Wi-Fi network**.

If you're testing only in an emulator instead of a physical phone:
- **Android emulator**: use `http://10.0.2.2/kallista-api`
- **iOS simulator**: `http://127.0.0.1/kallista-api` works fine

## 3. Start your PHP server

Make sure XAMPP/WAMP's Apache and MySQL are running, and that the
`kallista-api` folder (the `/backend` folder here) is in your server's
htdocs/www directory, with the database imported from
`schema.sql` / `kallista_app.sql`.

## 4. Run the app

```bash
npx expo start
```

Scan the QR code with the **Expo Go** app on your phone (download it
from the App Store or Google Play first), or press `a` / `i` in the
terminal to launch an Android/iOS emulator.

## What changed from the original

The original `App.js` was a React **web** app using `<div>`, inline
`style={{...}}` objects, and `fetch` pointed at `127.0.0.1`. This
version:

- Uses real React Native components (`View`, `Text`, `TouchableOpacity`,
  `TextInput`, `ScrollView`) instead of HTML/CSS, so it renders
  natively in Expo Go on iOS and Android.
- Uses `@react-navigation/native-stack` for screen transitions instead
  of manually swapping a `screen` state variable.
- Splits the one giant file into separate screen and component files
  under `src/` for maintainability.
- Fixed the onboarding API call to point at `profile_setup.php` (the
  actual file in your backend) instead of the non-existent
  `onboarding.php` referenced in the original.
- Opened up CORS in `backend/config.php` (`Access-Control-Allow-Origin: *`)
  since requests now come from the Expo Go app rather than a
  `localhost:3000` dev server.
- Centralized the API base URL in `src/api/client.js` so it's a single
  line to edit when your server IP changes.

All screens, copy, colors, and flows match the original 1:1 — this is
a faithful port, not a redesign.

## Project structure

```
kallista-expo/
├── App.js                  # Navigation stack — entry point
├── app.json                # Expo app config
├── package.json
├── src/
│   ├── api/client.js        # API_BASE + fetch helpers — EDIT THIS
│   ├── theme.js              # Color constants
│   ├── components/           # Shared UI (buttons, chips, inputs, nav)
│   └── screens/               # One file per screen
└── backend/                 # Your original PHP files (CORS updated)
```
