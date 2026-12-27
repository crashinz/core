/******************************************************************************
 * Chat Runtime Framework for ChatSpace
 * ---------------------------------------------------------------------------
 * File:
 *      chat-runtime.js
 *
 * Layer:
 *      Runtime
 *
 * Owner:
 *      Chat Runtime
 *
 * Purpose:
 *      Owns the Chat Runtime foundation.
 *
 *      ChatRuntime coordinates chat-specific runtime components while
 *      participating in the framework module lifecycle.
 *
 *      Build 000022-M adds active chat/channel navigation ownership.
 *
 * Build:
 *      000022-M
 *
 * ---------------------------------------------------------------------------
 * Build History
 * ---------------------------------------------------------------------------
 * Build 000022-A
 * - Introduced ChatRuntime foundation.
 * - Added ChatMessageStateService ownership and diagnostics.
 *
 * Build 000022-B
 * - Added ChatMessageRenderer ownership and diagnostics.
 *
 * Build 000022-C
 * - Added ChatEventRouter ownership and diagnostics.
 *
 * Build 000022-D
 * - Added ChatMessageActionService ownership and diagnostics.
 *
 * Build 000022-E
 * - Added ChatUnreadService ownership and diagnostics.
 *
 * Build 000022-F
 * - Added ChatReplyService ownership and diagnostics.
 *
 * Build 000022-G
 * - Added ChatComposerService ownership and diagnostics.
 *
 * Build 000022-H
 * - Added ChatTypingService ownership and diagnostics.
 *
 * Build 000022-I
 * - Added ChatMediaSendService ownership and diagnostics.
 *
 * Build 000022-J
 * - Added ChatPrivateChatService ownership and diagnostics.
 *
 * Build 000022-K
 * - Added ChatGameChatService ownership and diagnostics.
 *
 * Build 000022-L
 * - Added ChatPollService ownership and diagnostics.
 *
 * Build 000022-M
 * - Added ChatChannelNavigationService ownership and diagnostics.
 ******************************************************************************/

/**
 * @file chat-runtime.js
 *
 * Defines the Chat Runtime.
 */

import {

    CoreModule

} from "../../core/core-module.js";

import {

    ChatMessageStateService

} from "./services/chat-message-state-service.js";

import {

    ChatMessageRenderer

} from "./renderers/chat-message-renderer.js?v=20260915-emoji-inline-chat12";

import {

    ChatEventRouter

} from "./routing/chat-event-router.js?v=20260919-capabilities-chat12";

import {

    ChatMessageActionService

} from "./services/chat-message-action-service.js";

import {

    ChatUnreadService

} from "./services/chat-unread-service.js";

import { ChatMessageChimeService } from "./services/chat-message-chime-service.js?v=20260919-capabilities";
import { ChatPokeService } from "./services/chat-poke-service.js?v=20260919-capabilities";

import {

    ChatReplyService

} from "./services/chat-reply-service.js?v=20260917-send-recovery";

import {

    ChatComposerService

} from "./services/chat-composer-service.js?v=20260917-send-recovery";

import {

    ChatTypingService

} from "./services/chat-typing-service.js";

import {

    ChatMediaSendService

} from "./services/chat-media-send-service.js";

import {

    ChatPrivateChatService

} from "./services/chat-private-chat-service.js?v=20260924e1";

import {

    ChatGameChatService

} from "./services/chat-game-chat-service.js?reliability=20260917&v=20260915-rematch-chat-chat12";

import {

    ChatPollService

} from "./services/chat-poll-service.js?v=20260917-recovery";

import {

    ChatChannelNavigationService

} from "./services/chat-channel-navigation-service.js?v=20260913-channel-drafts-chat12";

//--------------------------------------------------
// Chat Runtime
//--------------------------------------------------

/**
 * Coordinates chat runtime components.
 *
 * ChatRuntime owns the lifetime of all internal chat runtime components.
 */
export class ChatRuntime extends CoreModule {

    //--------------------------------------------------
    // Private Fields
    //--------------------------------------------------

    /**
     * Message state runtime component.
     */
    #messages = null;

    /**
     * Private chat lifecycle runtime component.
     */
    #privateChats = null;

    /**
     * Unread orchestration runtime component.
     */
    #unread = null;

    #notifications = null;
    pokes = new ChatPokeService();

    /**
     * Reply draft runtime component.
     */
    #reply = null;

    /**
     * Typing workflow runtime component.
     */
    #typing = null;

    /**
     * Composer send workflow runtime component.
     */
    #composer = null;

    /**
     * Media send workflow runtime component.
     */
    #mediaSend = null;

    /**
     * Game chat integration runtime component.
     */
    #gameChat = null;

    /**
     * Channel navigation runtime component.
     */
    #navigation = null;

    /**
     * Main polling transport runtime component.
     */
    #poll = null;

    /**
     * Message renderer runtime component.
     */
    #renderer = null;

    /**
     * Event router runtime component.
     */
    #events = null;

    /**
     * Message action runtime component.
     */
    #actions = null;

    //--------------------------------------------------
    // Constructor
    //--------------------------------------------------

    /**
     * Creates the Chat Runtime.
     */
    constructor() {

        super({

            id: "chat-runtime",

            name: "Chat Runtime",

            version: "1.0.0",

            description:
                "Coordinates chat runtime components.",

            metadata: {}

        });

    }

    //--------------------------------------------------
    // Public Runtime Components
    //--------------------------------------------------

    /**
     * Returns the Chat Message State Service.
     *
     * @returns {ChatMessageStateService}
     *         Message state runtime component.
     */
    get messages() {

        return this.#messages;

    }

    /**
     * Returns the Chat Private Chat Service.
     *
     * @returns {ChatPrivateChatService}
     *         Private chat lifecycle runtime component.
     */
    get privateChats() {

        return this.#privateChats;

    }

    /**
     * Returns the Chat Unread Service.
     *
     * @returns {ChatUnreadService}
     *         Unread orchestration runtime component.
     */
    get unread() {

        return this.#unread;

    }

    /**
     * Returns the Chat Reply Service.
     *
     * @returns {ChatReplyService}
     *         Reply draft runtime component.
     */
    get notifications() {
        return this.#notifications;
    }

    get reply() {

        return this.#reply;

    }

    /**
     * Returns the Chat Typing Service.
     *
     * @returns {ChatTypingService}
     *         Typing workflow runtime component.
     */
    get typing() {

        return this.#typing;

    }

    /**
     * Returns the Chat Composer Service.
     *
     * @returns {ChatComposerService}
     *         Composer send workflow runtime component.
     */
    get composer() {

        return this.#composer;

    }

    /**
     * Returns the Chat Media Send Service.
     *
     * @returns {ChatMediaSendService}
     *         Media send workflow runtime component.
     */
    get mediaSend() {

        return this.#mediaSend;

    }

    /**
     * Returns the Chat Game Chat Service.
     *
     * @returns {ChatGameChatService}
     *         Game chat integration runtime component.
     */
    get gameChat() {

        return this.#gameChat;

    }

    /**
     * Returns the Chat Channel Navigation Service.
     *
     * @returns {ChatChannelNavigationService}
     *         Channel navigation runtime component.
     */
    get navigation() {

        return this.#navigation;

    }

    /**
     * Returns the Chat Poll Service.
     *
     * @returns {ChatPollService}
     *         Main polling transport runtime component.
     */
    get poll() {

        return this.#poll;

    }

    /**
     * Returns the Chat Message Renderer.
     *
     * @returns {ChatMessageRenderer}
     *         Message renderer runtime component.
     */
    get renderer() {

        return this.#renderer;

    }

    /**
     * Returns the Chat Event Router.
     *
     * @returns {ChatEventRouter}
     *         Event router runtime component.
     */
    get events() {

        return this.#events;

    }

    /**
     * Returns the Chat Message Action Service.
     *
     * @returns {ChatMessageActionService}
     *         Message action runtime component.
     */
    get actions() {

        return this.#actions;

    }

    //--------------------------------------------------
    // Public Diagnostics
    //--------------------------------------------------

    /**
     * Returns runtime diagnostic information.
     *
     * @returns {Object}
     *         Chat Runtime diagnostics.
     */
    getDiagnostics() {

        return Object.freeze({

            id:
                this.id,

            name:
                this.name,

            build:
                "000022-M",

            messages:
                this.#messages?.getDiagnostics() ?? null,

            privateChats:
                this.#privateChats?.getDiagnostics() ?? null,

            unread:
                this.#unread?.getDiagnostics() ?? null,

            notifications: this.#notifications?.getDiagnostics() ?? null,

            reply:
                this.#reply?.getDiagnostics() ?? null,

            typing:
                this.#typing?.getDiagnostics() ?? null,

            composer:
                this.#composer?.getDiagnostics() ?? null,

            mediaSend:
                this.#mediaSend?.getDiagnostics() ?? null,

            gameChat:
                this.#gameChat?.getDiagnostics() ?? null,

            navigation:
                this.#navigation?.getDiagnostics() ?? null,

            poll:
                this.#poll?.getDiagnostics() ?? null,

            renderer:
                this.#renderer?.getDiagnostics() ?? null,

            events:
                this.#events?.getDiagnostics() ?? null,

            actions:
                this.#actions?.getDiagnostics() ?? null

        });

    }

    //--------------------------------------------------
    // Protected Lifecycle Hooks
    //--------------------------------------------------

    /**
     * Called when the Chat Runtime is initialized.
     */
    onInitialize() {

        this.#createMessages();

        this.#createPrivateChats();

        this.#createUnread();

        this.#notifications = new ChatMessageChimeService();
        this.#notifications.initialize();

        this.#createReply();

        this.#createTyping();

        this.#createComposer();

        this.#createMediaSend();

        this.#createGameChat();

        this.#createNavigation();

        this.#createRenderer();

        this.#createEvents();

        this.#createPoll();

        this.#createActions();

    }

    /**
     * Called when the Chat Runtime is destroyed.
     */
    onDestroy() {

        this.#actions?.destroy();

        this.#poll?.destroy();

        this.#events?.destroy();

        this.#renderer?.destroy();

        this.#navigation?.destroy();

        this.#gameChat?.destroy();

        this.#mediaSend?.destroy();

        this.#composer?.destroy();

        this.#typing?.destroy();

        this.#reply?.destroy();

        this.#notifications?.destroy();
        this.pokes.destroy();
        this.#unread?.destroy();

        this.#privateChats?.destroy();

        this.#messages?.destroy();

    }

    //--------------------------------------------------
    // Private Methods
    //--------------------------------------------------

    /**
     * Creates the message state runtime component.
     */
    #createMessages() {

        this.#messages =
            new ChatMessageStateService(
                this
            );

        this.#messages.initialize();

    }

    /**
     * Creates the private chat lifecycle runtime component.
     */
    #createPrivateChats() {

        this.#privateChats =
            new ChatPrivateChatService(
                this
            );

        this.#privateChats.initialize();

    }

    /**
     * Creates the unread orchestration runtime component.
     */
    #createUnread() {

        this.#unread =
            new ChatUnreadService(
                this
            );

        this.#unread.initialize();

    }

    /**
     * Creates the reply draft runtime component.
     */
    #createReply() {

        this.#reply =
            new ChatReplyService(
                this
            );

        this.#reply.initialize();

    }

    /**
     * Creates the typing workflow runtime component.
     */
    #createTyping() {

        this.#typing =
            new ChatTypingService(
                this
            );

        this.#typing.initialize();

    }

    /**
     * Creates the composer send workflow runtime component.
     */
    #createComposer() {

        this.#composer =
            new ChatComposerService(
                this
            );

        this.#composer.initialize();

    }

    /**
     * Creates the media send workflow runtime component.
     */
    #createMediaSend() {

        this.#mediaSend =
            new ChatMediaSendService(
                this
            );

        this.#mediaSend.initialize();

    }

    /**
     * Creates the game chat integration runtime component.
     */
    #createGameChat() {

        this.#gameChat =
            new ChatGameChatService(
                this
            );

        this.#gameChat.initialize();

    }

    /**
     * Creates the channel navigation runtime component.
     */
    #createNavigation() {

        this.#navigation =
            new ChatChannelNavigationService(
                this
            );

        this.#navigation.initialize();

    }

    /**
     * Creates the message renderer runtime component.
     */
    #createRenderer() {

        this.#renderer =
            new ChatMessageRenderer(
                this
            );

        this.#renderer.initialize();

    }

    /**
     * Creates the event router runtime component.
     */
    #createEvents() {

        this.#events =
            new ChatEventRouter(
                this
            );

        this.#events.initialize();

    }

    /**
     * Creates the main polling transport runtime component.
     */
    #createPoll() {

        this.#poll =
            new ChatPollService(
                this
            );

        this.#poll.initialize();

    }

    /**
     * Creates the message action runtime component.
     */
    #createActions() {

        this.#actions =
            new ChatMessageActionService(
                this
            );

        this.#actions.initialize();

    }

}

export default ChatRuntime;
