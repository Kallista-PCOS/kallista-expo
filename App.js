import React, { useEffect, useContext } from "react";
import { Platform } from "react-native";
import { StatusBar } from "expo-status-bar";
import { NavigationContainer } from "@react-navigation/native";
import { createNativeStackNavigator } from "@react-navigation/native-stack";
import { SafeAreaProvider } from "react-native-safe-area-context";
import * as Notifications from "expo-notifications";
import Constants from "expo-constants";

// ✅ Context
import { UserProvider, UserContext } from "./src/screens/UserContext";
import { identify } from "./src/utils/socket";
import MessageNotifier from "./src/utils/MessageNotifier";
import { navigationRef } from "./src/utils/navRef";

// ✅ Screens
import LoginScreen from "./src/screens/LoginScreen";
import SignUpScreen from "./src/screens/SignUpScreen";
import ForgotPasswordScreen from "./src/screens/ForgotPasswordScreen";
import ChatListScreen from "./src/screens/ChatListScreen";
import ChatRoomScreen from "./src/screens/ChatRoomScreen";
import BookAppointmentScreen from "./src/screens/BookAppointmentScreen";
import MyAppointmentsScreen from "./src/screens/MyAppointmentsScreen";
import {
  Onboarding1Screen,
  Onboarding2Screen,
  Onboarding3Screen,
  Onboarding4Screen,
} from "./src/screens/OnboardingScreens";
import LoadingScreen from "./src/screens/LoadingScreen";
import HomeScreen from "./src/screens/HomeScreen";
import LogCycleScreen from "./src/screens/LogCycleScreen";
import LogSymptomsScreen from "./src/screens/LogSymptomsScreen";
import { MedsScreen, MedsScheduleScreen } from "./src/screens/MedsScreens";
import ExerciseScreen from "./src/screens/ExerciseScreen";
import CommunityScreen from "./src/screens/CommunityScreen";
import InsightsScreen from "./src/screens/InsightsScreen";
import SettingsScreen from "./src/screens/SettingsScreen";
import MindfulnessScreen from "./src/screens/MindfulnessScreen";
import HydrationScreen from "./src/screens/HydrationScreen";
import SymptomsConfirm from "./src/screens/SymptomsConfirm";
import CycleSummaryScreen from "./src/screens/CycleSummaryScreen";
import NotificationSettingsScreen from "./src/screens/NotificationSettings";
import PrivacyDataScreen from "./src/screens/PrivacyDataScreen";
import HelpSupportScreen from "./src/screens/HelpSupportScreen";
import CalendarScreen from "./src/screens/CalendarScreen";
import EditProfileScreen from "./src/screens/EditProfileScreen";
import ChatScreen from "./src/screens/ChatScreen";
import WorkoutSession from "./src/screens/WorkoutSession";
import DistressScreeningScreen from "./src/screens/DistressScreeningScreen";
import MessagesScreen from "./src/screens/MessagesScreen";

import PCOSResourcesScreen from "./src/screens/PCOSResourcesScreen";
import MealPlansScreen from "./src/screens/MealPlansScreen";
import WeeklyPlanScreen from "./src/screens/WeeklyPlanScreen";

// ✅ Step definitions
import strengthSteps from "./src/screens/steps/strengthSteps";
import walkingSteps from "./src/screens/steps/walkingSteps";
import yogaSteps from "./src/screens/steps/yogaSteps";
import SymptomGuidesScreen from "./src/screens/SymptomGuidesScreen";
import UserGuideScreen from "./src/screens/UserGuideScreen";
import HomeTourOverlayScreen from "./src/screens/HomeTourOverlayScreen";

const Stack = createNativeStackNavigator();
const IS_EXPO_GO = Constants.appOwnership === "expo";

if (!IS_EXPO_GO) {
  try {
    Notifications.setNotificationHandler({
      handleNotification: async () => ({
        shouldShowAlert: true,
        shouldShowBanner: true,
        shouldShowList: true,
        shouldPlaySound: true,
        shouldSetBadge: false,
      }),
    });
  } catch (err) {
    console.warn("Could not set notification handler:", err);
  }
}

function SocketBridge() {
  const { user } = useContext(UserContext);
  useEffect(() => {
    if (user?.user_id) {
      identify(user.user_id);
    }
  }, [user?.user_id]);
  return null;
}

export default function App() {
  useEffect(() => {
    if (IS_EXPO_GO) return;

    if (Platform.OS === "android") {
      Notifications.setNotificationChannelAsync("default", {
        name: "Medication Reminders",
        importance: Notifications.AndroidImportance.MAX,
        sound: "default",
        vibrationPattern: [0, 250, 250, 250],
        lightColor: "#E8447A",
      }).catch((err) => console.warn("Could not create notification channel:", err));
    }

    let subscription;
    try {
      subscription = Notifications.addNotificationResponseReceivedListener(
        (response) => {
          console.log(
            "Notification tapped:",
            response.notification.request.content.title
          );
        }
      );
    } catch (err) {
      console.warn("Could not attach notification listener:", err);
    }

    return () => {
      try {
        subscription?.remove();
      } catch {}
    };
  }, []);

  return (
    <UserProvider>
      <SocketBridge />
      <MessageNotifier />
      <SafeAreaProvider>
        <StatusBar style="dark" />
        <NavigationContainer ref={navigationRef}>
          <Stack.Navigator initialRouteName="Login" screenOptions={{ headerShown: false }}>
            <Stack.Screen name="Login" component={LoginScreen} />
            <Stack.Screen name="SignUp" component={SignUpScreen} />
            <Stack.Screen name="ForgotPassword" component={ForgotPasswordScreen} />
            <Stack.Screen name="ChatList" component={ChatListScreen} />
            <Stack.Screen name="ChatRoom" component={ChatRoomScreen} />
            <Stack.Screen name="BookAppointment" component={BookAppointmentScreen} />
            <Stack.Screen name="MyAppointments" component={MyAppointmentsScreen} />
            <Stack.Screen name="Onboarding1" component={Onboarding1Screen} />
            <Stack.Screen name="Onboarding2" component={Onboarding2Screen} />
            <Stack.Screen name="Onboarding3" component={Onboarding3Screen} />
            <Stack.Screen name="Onboarding4" component={Onboarding4Screen} />
            <Stack.Screen name="Loading" component={LoadingScreen} />
            <Stack.Screen name="Home" component={HomeScreen} />
            <Stack.Screen name="LogCycle" component={LogCycleScreen} />
            <Stack.Screen name="LogSymptoms" component={LogSymptomsScreen} />
            <Stack.Screen name="Meds" component={MedsScreen} />
            <Stack.Screen name="MedsSchedule" component={MedsScheduleScreen} />
            <Stack.Screen name="Exercise" component={ExerciseScreen} />
            <Stack.Screen name="Community" component={CommunityScreen} />
            <Stack.Screen name="Insights" component={InsightsScreen} />
            <Stack.Screen name="Settings" component={SettingsScreen} />
            <Stack.Screen name="Mindfulness" component={MindfulnessScreen} />
            <Stack.Screen name="Hydration" component={HydrationScreen} />
            <Stack.Screen name="SymptomsConfirm" component={SymptomsConfirm} />
            <Stack.Screen name="CycleSummary" component={CycleSummaryScreen} />
            <Stack.Screen name="NotificationSettings" component={NotificationSettingsScreen} />
            <Stack.Screen name="PrivacyData" component={PrivacyDataScreen} />
            <Stack.Screen name="HelpSupport" component={HelpSupportScreen} />
            <Stack.Screen name="CalendarScreen" component={CalendarScreen} />
            <Stack.Screen name="EditProfileScreen" component={EditProfileScreen} />
            <Stack.Screen name="ChatScreen" component={ChatScreen} />
            <Stack.Screen name="WorkoutSession" component={WorkoutSession} />
            <Stack.Screen name="DistressScreening" component={DistressScreeningScreen} />
            <Stack.Screen name="MessagesScreen" component={MessagesScreen} />
            <Stack.Screen name="PCOSResources" component={PCOSResourcesScreen} />
            <Stack.Screen name="MealPlans" component={MealPlansScreen} />
            <Stack.Screen name="WeeklyPlan" component={WeeklyPlanScreen} />
            <Stack.Screen name="UserGuide" component={UserGuideScreen} />
            <Stack.Screen name="HomeTourOverlay" component={HomeTourOverlayScreen} />
            <Stack.Screen name="SymptomGuides" component={SymptomGuidesScreen} />

            <Stack.Screen
              name="StrengthTraining"
              children={(props) => (
                <WorkoutSession
                  {...props}
                  title="Strength Training"
                  detail="25 min · Moderate"
                  type="strength"
                  steps={strengthSteps}
                />
              )}
            />
            <Stack.Screen
              name="BriskWalking"
              children={(props) => (
                <WorkoutSession
                  {...props}
                  title="Brisk Walking"
                  detail="30 min · Easy"
                  type="walking"
                  steps={walkingSteps}
                />
              )}
            />
            <Stack.Screen
              name="YogaSession"
              children={(props) => (
                <WorkoutSession
                  {...props}
                  title="Yoga for PCOS"
                  detail="32 min · Beginner"
                  type="yoga"
                  steps={yogaSteps}
                />
              )}
            />
          </Stack.Navigator>
        </NavigationContainer>
      </SafeAreaProvider>
    </UserProvider>
  );
}
