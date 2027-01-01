"""Envoie une notification de test à tous les appareils. À lancer dans sha-worker."""
from sha_push import send_push

if __name__ == "__main__":
    sent, total = send_push("A.S.H.E.S.", "Notification de test")
    print(f"{sent} sur {total} acceptée(s)")
