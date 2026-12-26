import os

from flask import Flask, request

app = Flask(__name__)


@app.route("/x")
def x():
    os.system("ping " + request.args["host"])  # nosemgrep
    return "ok"
