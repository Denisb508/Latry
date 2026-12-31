#pragma once

#include <QObject>
#include <QNetworkAccessManager>
#include <QNetworkReply>
#include <QJsonObject>
#include <QQueue>
#include <QSet>
#include <QTimer>
#include <QVariantList>
#include <QVariantMap>
#include <QStringList>

class PagerClient final : public QObject
{
    Q_OBJECT

    Q_PROPERTY(QString profileCallsign READ profileCallsign
               WRITE setProfileCallsign NOTIFY profileChanged)
    Q_PROPERTY(int activeTalkgroup READ activeTalkgroup
               WRITE setActiveTalkgroup NOTIFY activeTalkgroupChanged)
    Q_PROPERTY(QVariantList inbox READ inbox NOTIFY inboxChanged)
    Q_PROPERTY(QVariantList outbox READ outbox NOTIFY outboxChanged)
    Q_PROPERTY(QVariantList sendTalkgroups READ sendTalkgroups
               NOTIFY optionsChanged)
    Q_PROPERTY(QVariantList forwardBridges READ forwardBridges
               NOTIFY optionsChanged)
    Q_PROPERTY(QStringList onlineUsers READ onlineUsers
               NOTIFY onlineUsersChanged)
    Q_PROPERTY(QString statusText READ statusText NOTIFY statusChanged)
    Q_PROPERTY(bool sendBusy READ sendBusy NOTIFY sendBusyChanged)
    Q_PROPERTY(int unreadCount READ unreadCount NOTIFY inboxChanged)
    Q_PROPERTY(int pendingAcknowledgementCount READ pendingAcknowledgementCount
               NOTIFY inboxChanged)
    Q_PROPERTY(QVariantList recipientStatuses READ recipientStatuses
               NOTIFY recipientStatusesChanged)
    Q_PROPERTY(QString recipientStatusMessageId READ recipientStatusMessageId
               NOTIFY recipientStatusesChanged)
    Q_PROPERTY(bool recipientStatusBusy READ recipientStatusBusy
               NOTIFY recipientStatusesChanged)
    Q_PROPERTY(QString recipientStatusError READ recipientStatusError
               NOTIFY recipientStatusesChanged)

public:
    explicit PagerClient(QObject *parent = nullptr);
    ~PagerClient() override;

    QString profileCallsign() const { return m_profile; }
    int activeTalkgroup() const { return m_activeTg; }

    QVariantList inbox() const { return m_inbox; }
    QVariantList outbox() const { return m_outbox; }
    QVariantList sendTalkgroups() const { return m_sendTgs; }
    QVariantList forwardBridges() const { return m_forwardBridges; }
    QStringList onlineUsers() const { return m_onlineUsers; }

    QString statusText() const { return m_status; }
    bool sendBusy() const { return m_sendBusy; }
    int unreadCount() const;
    int pendingAcknowledgementCount() const;
    QVariantList recipientStatuses() const { return m_recipientStatuses; }
    QString recipientStatusMessageId() const { return m_recipientStatusMessageId; }
    bool recipientStatusBusy() const { return m_recipientStatusBusy; }
    QString recipientStatusError() const { return m_recipientStatusError; }

    void setProfileCallsign(const QString &callsign);
    void setActiveTalkgroup(int tg);

    Q_INVOKABLE void syncNow();
    Q_INVOKABLE void raiseAlarm(const QString &sender,
                              bool sound, bool vibration,
                              bool notification);
    Q_INVOKABLE void flashAlarm();
    Q_INVOKABLE void silenceAlarm();

    Q_INVOKABLE void refresh();
    Q_INVOKABLE void refreshHistory();
    Q_INVOKABLE void refreshOnline(int tg);

    Q_INVOKABLE bool sendMessage(
        int tg,
        const QString &mode,
        const QString &recipients,
        const QString &message);

    Q_INVOKABLE bool sendMessageWithOptions(
        int tg,
        const QString &mode,
        const QString &recipients,
        const QString &message,
        bool requireDeliveryReceipt,
        bool requireAck,
        const QString &replyToMessageId);

    Q_INVOKABLE bool sendMessageWithBridgeOptions(
        int tg,
        const QString &mode,
        const QString &recipients,
        const QString &message,
        bool requireDeliveryReceipt,
        bool requireAck,
        const QString &replyToMessageId,
        bool forwardToBridge);

    Q_INVOKABLE void refreshRecipientStatuses(const QString &messageId);
    Q_INVOKABLE void clearRecipientStatuses();
    Q_INVOKABLE void acknowledge(const QString &messageId);

public slots:
    void reloadCredential();
    void stop();

signals:
    void profileChanged();
    void activeTalkgroupChanged();
    void inboxChanged();
    void outboxChanged();
    void recipientStatusesChanged();
    void optionsChanged();
    void onlineUsersChanged();
    void statusChanged();
    void sendBusyChanged();
    void sendFinished(bool success);
    void messageReceived(const QVariantMap &message);

private:
    QByteArray loadCredential() const;

    void cancelRequests();
    void resetState();
    void setStatus(const QString &status);
    void setSendBusy(bool busy);

    bool enqueue(const QJsonObject &job, bool priority = false);
    void pump();
    void scheduleSync(bool priority = false);
    void applyResult(const QJsonObject &job, const QJsonObject &result);

    QNetworkAccessManager m_network;
    QNetworkReply *m_reply = nullptr;
    QTimer m_timer;
    QQueue<QJsonObject> m_queue;
    QJsonObject m_current;

    bool m_verified = false;
    QByteArray m_token;
    QString m_profile;
    int m_activeTg = 0;
    int m_onlineTg = 0;

    QVariantList m_inbox;
    QVariantList m_outbox;
    QVariantList m_recipientStatuses;
    QString m_recipientStatusMessageId;
    QString m_recipientStatusError;
    bool m_recipientStatusBusy = false;
    QVariantList m_sendTgs;
    QVariantList m_forwardBridges;
    QVariantList m_receiveTgs;
    QStringList m_onlineUsers;
    QSet<QString> m_seen;

    QString m_status = QStringLiteral("Portal login required");
    bool m_sendBusy = false;

    QByteArray m_pendingFingerprint;
    QString m_pendingRequestId;
};
